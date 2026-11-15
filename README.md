# Ender Storage Migration

Package optionnel `ender/storage-migration`, indépendant d'Odyssey, des bundles et de la console. Il dépend uniquement de `ender/storage` et fonctionne avec ses magasins JSON, YAML, SQLite et MySQL.

```php
use GalacticShrine\Ender\StorageMigration\DocumentMigrator;

$Migration = new DocumentMigrator($Source, $Target);
$Preview = $Migration->Preview('app.settings'); // lecture seule
$Receipt = $Migration->Copy('app.settings', $Preview->SourceRevision);
if (!$Migration->Verify($Receipt)) {
    throw new RuntimeException('La destination a changé après la copie.');
}
```

La destination doit être absente par défaut. Une destination existante exige de passer explicitement sa révision attendue en troisième argument de Copy. Une révision périmée à la source ou à la destination provoque StorageConflictException. Une clé source absente provoque OutOfBoundsException ; un document existant contenant un tableau vide est copiable.

La copie conserve les types et la clé. La révision de destination suit son propre historique : une nouvelle destination commence à 1. Le reçu contient les révisions et une empreinte du contenu ; l'aperçu ne contient aucune donnée du document.

## Limites explicites

Aucune suppression de la source, initialisation de schéma, création de dossier, énumération automatique ou migration de lots. Chaque appel porte sur un document ; plusieurs appels ne constituent pas une transaction. Préparer la destination avant usage.

Les magasins doivent être réellement distincts. Le même objet est refusé ; deux connexions ou objets pointant sur le même stockage ne sont pas détectables par le contrat abstrait. Ne pas utiliser d'alias de la source comme destination.

Le contrôle source porte sur l'instant de lecture. Une écriture postérieure peut avancer la source sans invalider la copie de l'instantané lu. Pour basculer une application, suspendre les écritures, sauvegarder, copier, vérifier puis changer sa configuration. Verify contrôle un instant et ne verrouille pas les écritures futures. L'empreinte n'est pas une signature et ne doit pas être exposée publiquement pour des données sensibles.

Les formats historiques de configuration et Odyssey nécessitent leurs adaptateurs d'import ; ce package copie les documents déjà compatibles avec VersionedStoreInterface.

## Tests

Les tests sont dans ce projet. La suite transversale les exécute depuis Php-Ender-QualityAssurance. Pour une installation isolée avant publication, déclarer le dépôt local d'ender/storage dans le consommateur Composer.
