<?php

namespace App\Support\Backup;

use FilesystemIterator;
use Illuminate\Support\Facades\File;
use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

// Sauvegardes de l'instance (#186) : un fichier zip par sauvegarde, avec la base et storage/app/.
//
// Une sauvegarde ne prend son nom définitif qu'une fois relue et contrôlée. Un fichier
// « sauvegarde-*.zip » est donc complet, et la rotation ne compte que ceux qui le sont encore.
//
// Le format est un CONTRAT entre versions : pendant une mise à jour, l'ancien code écrit la
// sauvegarde et le nouveau la contrôle. Le faire évoluer demande de continuer à lire l'ancien.
class BackupStore
{
    public const FORMAT = 1;

    public const KEEP = 5;

    private const SQL = 'base.sql';

    private const MANIFEST = 'manifeste.json';

    /** Téléversements en attente de Livewire : sans valeur, et ils disparaissent pendant la copie. */
    private const SKIPPED = ['private/livewire-tmp'];

    public function __construct(private DatabaseDump $database) {}

    /** Hors de storage/app/, que l'on sauvegarde, et hors de public/. */
    public function directory(): string
    {
        return storage_path('backups');
    }

    /** @return string chemin de la sauvegarde, complète et contrôlée */
    public function create(): string
    {
        $this->prepareDirectory();
        $lock = $this->lock();
        $name = 'sauvegarde-'.date('Y-m-d-His');
        $sql = $this->directory()."/{$name}.sql.partiel";
        $zip = $this->directory()."/{$name}.zip.partiel";
        $final = $this->directory()."/{$name}.zip";

        try {
            // Restes d'une sauvegarde interrompue : le verrou garantit qu'aucune n'est en cours.
            File::delete(File::glob($this->directory().'/sauvegarde-*.partiel*'));

            if (is_file($final)) {
                throw new RuntimeException('Une sauvegarde vient d\'être faite à la même seconde. Relance la commande.');
            }

            touch($sql);
            chmod($sql, 0600);
            $database = $this->database->write($sql);
            $this->pack($zip, $sql, [
                'format' => self::FORMAT,
                'created_at' => date('c'),
                'engine' => $database['engine'],
                'engine_version' => $database['version'],
                'tables' => $database['tables'],
                'sql_sha256' => hash_file('sha256', $sql),
            ]);
            chmod($zip, 0600);
            $this->verify($zip);

            if (! rename($zip, $final)) {
                throw new RuntimeException("Impossible d'écrire {$final}.");
            }

            return $final;
        } finally {
            File::delete([$sql, $zip]);
            fclose($lock);
        }
    }

    /**
     * Supprime les plus anciennes sauvegardes valides au-delà de $keep. Les fichiers illisibles ne
     * sont ni comptés ni supprimés : ils ne doivent pas pousser dehors la dernière bonne sauvegarde.
     *
     * @return array{deleted: list<string>, unreadable: list<string>}
     */
    public function rotate(int $keep = self::KEEP): array
    {
        $valid = [];
        $unreadable = [];

        foreach ($this->files() as $file) {
            try {
                $this->verify($file);
                $valid[] = $file;
            } catch (RuntimeException) {
                $unreadable[] = $file;
            }
        }

        $deleted = array_slice($valid, max(1, $keep));
        File::delete($deleted);

        return ['deleted' => $deleted, 'unreadable' => $unreadable];
    }

    /** @return list<string> de la plus récente à la plus ancienne (la date est dans le nom) */
    public function files(): array
    {
        $files = File::glob($this->directory().'/sauvegarde-*.zip');
        rsort($files);

        return $files;
    }

    /**
     * Relit la sauvegarde en entier : empreinte de la base, somme de contrôle de chaque fichier.
     *
     * @return array{format: int, created_at: string, engine: string, engine_version: string, tables: array<string, int>, sql_sha256: string}
     */
    public function verify(string $path): array
    {
        $zip = $this->open($path);

        try {
            try {
                $manifest = json_decode((string) $zip->getFromName(self::MANIFEST), true, 8, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new RuntimeException("{$path} n'est pas une sauvegarde de Club'O'Clock, ou elle est incomplète.");
            }

            if (($manifest['format'] ?? null) !== self::FORMAT) {
                throw new RuntimeException("{$path} vient d'une version plus récente de Club'O'Clock.");
            }

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);

                if (str_contains('/'.$name.'/', '/../') || str_starts_with($name, '/')) {
                    throw new RuntimeException("{$path} contient un chemin interdit : {$name}.");
                }

                $this->verifyEntry($zip, $path, $name, $name === self::SQL ? (string) $manifest['sql_sha256'] : null);
            }

            if ($zip->locateName(self::SQL) === false) {
                throw new RuntimeException("{$path} ne contient pas la base de données.");
            }

            return $manifest;
        } finally {
            $zip->close();
        }
    }

    /** Remet la base ET storage/app/ dans l'état de la sauvegarde. */
    public function restore(string $path): void
    {
        $manifest = $this->verify($path);
        $engine = $this->database->engine();

        if ($manifest['engine'] !== $engine) {
            throw new RuntimeException("Cette sauvegarde vient d'une base {$manifest['engine']}, et celle-ci est {$engine} : les deux ne se rechargent pas l'une dans l'autre.");
        }

        $this->prepareDirectory();
        $lock = $this->lock();
        $work = $this->directory().'/restauration';

        try {
            // Tout ce qui peut manquer de place se joue ici, avant de toucher à quoi que ce soit.
            File::deleteDirectory($work);
            $zip = $this->open($path);
            $extracted = $zip->extractTo($work);
            $zip->close();

            if (! $extracted) {
                throw new RuntimeException('Impossible d\'extraire la sauvegarde : espace disque insuffisant ?');
            }

            $this->database->load($work.'/'.self::SQL);
            $this->replaceFiles($work.'/storage/app');
        } finally {
            File::deleteDirectory($work);
            fclose($lock);
        }
    }

    /**
     * Tables que la restauration supprimera sans les recréer.
     *
     * @return list<string>
     */
    public function tablesLostByRestoring(string $path): array
    {
        return array_values(array_diff($this->database->currentTables(), array_keys($this->verify($path)['tables'])));
    }

    /** Le dossier lui-même reste en place : il peut être un lien ou un montage chez l'hébergeur. */
    private function replaceFiles(string $source): void
    {
        $target = (string) realpath(storage_path('app'));

        if ($target === '' || ! is_dir($source)) {
            throw new RuntimeException('La base est restaurée, mais pas storage/app : dossier introuvable.');
        }

        File::cleanDirectory($target);

        if (! File::copyDirectory($source, $target)) {
            throw new RuntimeException('La base est restaurée, mais la copie de storage/app a échoué. Relance la commande.');
        }
    }

    /** @param  array<string, mixed>  $manifest */
    private function pack(string $path, string $sql, array $manifest): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException("Impossible d'écrire {$path}.");
        }

        $ok = $zip->addFile($sql, self::SQL);
        $root = storage_path('app');
        $ok = $zip->addEmptyDir('storage/app') && $ok;
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($files as $file) {
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));

            if ($file->isLink() || $this->isSkipped($relative)) {
                continue;
            }

            $ok = ($file->isDir()
                ? $zip->addEmptyDir('storage/app/'.$relative)
                : $zip->addFile($file->getPathname(), 'storage/app/'.$relative)) && $ok;
        }

        $ok = $zip->addFromString(self::MANIFEST, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)) && $ok;

        // C'est close() qui lit les fichiers et écrit l'archive : un disque plein se voit ici.
        if (! @$zip->close() || ! $ok) {
            throw new RuntimeException('Archive non écrite : espace disque insuffisant, ou fichier de storage/app illisible.');
        }
    }

    private function isSkipped(string $relative): bool
    {
        foreach (self::SKIPPED as $skipped) {
            if ($relative === $skipped || str_starts_with($relative, $skipped.'/')) {
                return true;
            }
        }

        return false;
    }

    private function open(string $path): ZipArchive
    {
        $zip = new ZipArchive;

        if (! is_file($path) || $zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException("Sauvegarde introuvable ou illisible : {$path}.");
        }

        return $zip;
    }

    private function verifyEntry(ZipArchive $zip, string $path, string $name, ?string $sha256): void
    {
        $stat = $zip->statName($name);
        $in = str_ends_with($name, '/') ? null : $zip->getStream($name);

        if ($in === null) {
            return;
        }

        if ($in === false || $stat === false) {
            throw new RuntimeException("{$path} est abîmée : {$name} est illisible.");
        }

        $crc = hash_init('crc32b');
        $sha = hash_init('sha256');

        while (! feof($in)) {
            $chunk = @fread($in, 1 << 16);

            if ($chunk === false) {
                break;
            }

            hash_update($crc, $chunk);
            hash_update($sha, $chunk);
        }

        fclose($in);

        if (hexdec(hash_final($crc)) !== ($stat['crc'] & 0xFFFFFFFF) || ($sha256 !== null && hash_final($sha) !== $sha256)) {
            throw new RuntimeException("{$path} est abîmée : {$name} ne correspond pas à son empreinte.");
        }
    }

    private function prepareDirectory(): void
    {
        File::ensureDirectoryExists($this->directory(), 0700);
        @chmod($this->directory(), 0700);

        // Le .htaccess racine bloque déjà /storage/. Ceci vaut pour un hébergement qui l'aurait perdu.
        if (! is_file($this->directory().'/.htaccess')) {
            @file_put_contents($this->directory().'/.htaccess', "Require all denied\n");
        }
    }

    /** @return resource */
    private function lock()
    {
        $lock = @fopen($this->directory().'/.verrou', 'c');

        if ($lock === false) {
            throw new RuntimeException("Impossible d'écrire dans {$this->directory()}.");
        }

        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Une sauvegarde ou une restauration est déjà en cours.');
        }

        return $lock;
    }
}
