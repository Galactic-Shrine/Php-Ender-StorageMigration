<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\StorageMigration\Tests;

use GalacticShrine\Ender\Storage\Exception\StorageConflictException;
use GalacticShrine\Ender\Storage\JsonStore;
use GalacticShrine\Ender\Storage\SqliteStore;
use GalacticShrine\Ender\Storage\VersionedStoreInterface;
use GalacticShrine\Ender\Storage\YamlStore;
use GalacticShrine\Ender\StorageMigration\DocumentMigrator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentMigratorTest extends TestCase
{
    public static function Backends(): iterable
    {
        foreach (['json', 'yaml', 'sqlite'] as $Source) {
            foreach (['json', 'yaml', 'sqlite'] as $Target) { yield "$Source -> $Target" => [$Source, $Target]; }
        }
    }

    #[DataProvider('Backends')]
    public function testTypedSnapshotAcrossRealBackends(string $SourceType, string $TargetType): void
    {
        if (($SourceType === 'yaml' || $TargetType === 'yaml') && !extension_loaded('yaml')) {
            $this->markTestSkipped('ext-yaml missing');
        }
        $this->WithStores(function (VersionedStoreInterface $Source, VersionedStoreInterface $Target): void {
            $Data = ['unicode' => 'Étoiles 🌌', 'float' => 1.0, 'int' => 1, 'numeric' => '001',
                'null' => null, 'false' => false, 'nested' => ['list' => [1, 'two', []]]];
            $Source->Save('app.settings', 0, ['old' => true]);
            $Source->Save('app.settings', 1, $Data);
            $Migration = new DocumentMigrator($Source, $Target);
            $Preview = $Migration->Preview('app.settings');
            self::assertSame(2, $Preview->SourceRevision);
            self::assertSame(0, $Preview->TargetRevision);
            self::assertFalse($Preview->IdenticalData);
            self::assertSame(0, $Target->Load('app.settings')['revision']);
            $Receipt = $Migration->Copy('app.settings', $Preview->SourceRevision);
            self::assertSame(2, $Receipt->SourceRevision);
            self::assertSame(1, $Receipt->TargetRevision);
            self::assertSame(['revision' => 1, 'data' => $Data], $Target->Load('app.settings'));
            self::assertSame(['revision' => 2, 'data' => $Data], $Source->Load('app.settings'));
            self::assertTrue($Migration->Verify($Receipt));
            self::assertTrue($Migration->Preview('app.settings')->IdenticalData);
            $Target->Save('app.settings', 1, $Data);
            self::assertFalse($Migration->Verify($Receipt), 'Even identical data at another revision invalidates the receipt.');
        }, $SourceType, $TargetType);
    }

    public function testMissingSourceCannotCreateAnEmptyTarget(): void
    {
        $this->WithStores(function (VersionedStoreInterface $Source, VersionedStoreInterface $Target): void {
            $Migration = new DocumentMigrator($Source, $Target);
            foreach ([fn () => $Migration->Preview('missing'), fn () => $Migration->Copy('missing', 1)] as $Operation) {
                try { $Operation(); self::fail('Missing document accepted'); }
                catch (\OutOfBoundsException) { self::assertSame(0, $Target->Load('missing')['revision']); }
            }
            $Source->Save('empty', 0, []);
            self::assertSame(1, $Migration->Copy('empty', 1)->TargetRevision);
            self::assertSame(['revision' => 1, 'data' => []], $Target->Load('empty'));
        });
    }

    public function testSourceAndDestinationChangesAreRejectedWithoutLostWrites(): void
    {
        $this->WithStores(function (VersionedStoreInterface $Source, VersionedStoreInterface $Target): void {
            $Source->Save('key', 0, ['source' => 1]);
            $Migration = new DocumentMigrator($Source, $Target);
            $Preview = $Migration->Preview('key');
            $Source->Save('key', 1, ['source' => 2]);
            try { $Migration->Copy('key', $Preview->SourceRevision); self::fail('Stale source accepted'); }
            catch (StorageConflictException) { self::assertSame(0, $Target->Load('key')['revision']); }
            $Target->Save('key', 0, ['target' => 'winner']);
            try { $Migration->Copy('key', 2); self::fail('Implicit overwrite accepted'); }
            catch (StorageConflictException) { self::assertSame(['target' => 'winner'], $Target->Load('key')['data']); }
            $Preview = $Migration->Preview('key');
            $Target->Save('key', 1, ['target' => 'newer']);
            try { $Migration->Copy('key', 2, $Preview->TargetRevision); self::fail('Stale target accepted'); }
            catch (StorageConflictException) { self::assertSame(['target' => 'newer'], $Target->Load('key')['data']); }
            $Receipt = $Migration->Copy('key', 2, 2);
            self::assertSame(3, $Receipt->TargetRevision);
            self::assertTrue($Migration->Verify($Receipt));
            self::assertSame(['revision' => 2, 'data' => ['source' => 2]], $Source->Load('key'));
        });
    }

    public function testDestinationRaceIsHandledByAtomicBackendWrite(): void
    {
        $this->WithStores(function (VersionedStoreInterface $Source, VersionedStoreInterface $Target): void {
            $Source->Save('key', 0, ['source' => true]);
            $RacingTarget = new class($Target) implements VersionedStoreInterface {
                public function __construct(private VersionedStoreInterface $Inner) {}
                public function Load(string $Key): array { return $this->Inner->Load($Key); }
                public function Save(string $Key, int $ExpectedRevision, array $Data): int {
                    $this->Inner->Save($Key, 0, ['concurrent' => true]);
                    return $this->Inner->Save($Key, $ExpectedRevision, $Data);
                }
            };
            try { (new DocumentMigrator($Source, $RacingTarget))->Copy('key', 1); self::fail('Race lost a write'); }
            catch (StorageConflictException) {
                self::assertSame(['concurrent' => true], $Target->Load('key')['data']);
                self::assertSame(['source' => true], $Source->Load('key')['data']);
            }
        });
    }

    public function testCopyIsSnapshotBasedWhenSourceChangesAfterRead(): void
    {
        $this->WithStores(function (VersionedStoreInterface $Source, VersionedStoreInterface $Target): void {
            $Source->Save('key', 0, ['version' => 'snapshot']);
            $RacingSource = new class($Source) implements VersionedStoreInterface {
                public function __construct(private VersionedStoreInterface $Inner) {}
                public function Load(string $Key): array {
                    $Snapshot = $this->Inner->Load($Key);
                    $this->Inner->Save($Key, $Snapshot['revision'], ['version' => 'later']);
                    return $Snapshot;
                }
                public function Save(string $Key, int $ExpectedRevision, array $Data): int { throw new \LogicException('Never write to source'); }
            };
            $Migration = new DocumentMigrator($RacingSource, $Target);
            $Receipt = $Migration->Copy('key', 1);
            self::assertSame(['version' => 'snapshot'], $Target->Load('key')['data']);
            self::assertSame(['version' => 'later'], $Source->Load('key')['data']);
            self::assertTrue($Migration->Verify($Receipt));
        });
    }

    public function testTargetFailurePropagatesAndPreservesSource(): void
    {
        $this->WithStores(function (VersionedStoreInterface $Source): void {
            $Source->Save('key', 0, ['keep' => true]);
            $Failure = new \RuntimeException('Backend unavailable');
            $Broken = new class($Failure) implements VersionedStoreInterface {
                public function __construct(private \RuntimeException $Failure) {}
                public function Load(string $Key): array { throw $this->Failure; }
                public function Save(string $Key, int $ExpectedRevision, array $Data): int { throw $this->Failure; }
            };
            $Migration = new DocumentMigrator($Source, $Broken);
            try { $Migration->Copy('key', 1); self::fail('Failure swallowed'); }
            catch (\RuntimeException $Error) { self::assertSame($Failure, $Error); }
            self::assertSame(['revision' => 1, 'data' => ['keep' => true]], $Source->Load('key'));
        });
    }

    public function testInvalidInputsNeverWriteToTarget(): void
    {
        $this->WithStores(function (VersionedStoreInterface $Source, VersionedStoreInterface $Target): void {
            $Source->Save('key', 0, []);
            $Migration = new DocumentMigrator($Source, $Target);
            foreach ([
                fn () => new DocumentMigrator($Source, $Source),
                fn () => $Migration->Copy('key', 0),
                fn () => $Migration->Copy('key', -1),
                fn () => $Migration->Copy('key', 1, -1),
                fn () => $Migration->Copy('key', 1, PHP_INT_MAX),
                fn () => $Migration->Copy('../key', 1),
            ] as $Operation) {
                try { $Operation(); self::fail('Invalid input accepted'); }
                catch (\InvalidArgumentException) { self::assertSame(0, $Target->Load('key')['revision']); }
            }
        });
    }


    public function testReceiptDetectsPayloadChangeEvenAtTheSameRevision(): void
    {
        $this->WithStores(function (VersionedStoreInterface $Source, VersionedStoreInterface $Target): void {
            $Source->Save('key', 0, ['number' => 1.0]);
            $MutableView = new class($Target) implements VersionedStoreInterface {
                public bool $Tamper = false;
                public function __construct(private VersionedStoreInterface $Inner) {}
                public function Load(string $Key): array {
                    $Document = $this->Inner->Load($Key);
                    if ($this->Tamper) { $Document['data']['number'] = 1; }
                    return $Document;
                }
                public function Save(string $Key, int $ExpectedRevision, array $Data): int {
                    return $this->Inner->Save($Key, $ExpectedRevision, $Data);
                }
            };
            $Migration = new DocumentMigrator($Source, $MutableView);
            $Receipt = $Migration->Copy('key', 1);
            self::assertTrue($Migration->Verify($Receipt));
            $MutableView->Tamper = true;
            self::assertFalse($Migration->Verify($Receipt), 'The content fingerprint must distinguish int from float.');
            self::assertSame(1, $Target->Load('key')['revision']);
        });
    }

    private function WithStores(\Closure $Run, string $SourceType = 'json', string $TargetType = 'sqlite'): void
    {
        $Directory = sys_get_temp_dir() . '/ender-migration-' . bin2hex(random_bytes(8));
        mkdir($Directory, 0700);
        try {
            mkdir($Directory . '/source', 0700);
            mkdir($Directory . '/target', 0700);
            $Source = $this->Store($SourceType, $Directory . '/source');
            $Target = $this->Store($TargetType, $Directory . '/target');
            $Run($Source, $Target);
        } finally {
            unset($Source, $Target);
            foreach (['source', 'target'] as $Subdirectory) {
                foreach (glob($Directory . '/' . $Subdirectory . '/*') ?: [] as $File) { unlink($File); }
                rmdir($Directory . '/' . $Subdirectory);
            }
            rmdir($Directory);
        }
    }

    private function Store(string $Type, string $Directory): VersionedStoreInterface
    {
        if ($Type === 'json') { return new JsonStore($Directory); }
        if ($Type === 'yaml') { return new YamlStore($Directory); }
        $Store = new SqliteStore(new \PDO('sqlite::memory:'));
        $Store->InitializeSchema();
        return $Store;
    }
}
