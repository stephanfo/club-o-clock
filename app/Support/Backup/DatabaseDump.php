<?php

namespace App\Support\Backup;

use Illuminate\Support\Facades\DB;
use PDO;
use Pdo\Mysql;
use RuntimeException;
use Throwable;

// Export et rechargement de la base en PHP pur (#186). Ni `mysqldump` ni client `mysql` : un
// mutualisé peut ne pas les offrir, et un poste MySQL 8.4 n'a pas celui de MariaDB. Le mot de passe ne
// passe donc jamais par une ligne de commande, visible des autres comptes du serveur.
//
// Le fichier produit est du SQL ordinaire, importable aussi par phpMyAdmin. Sa seule particularité :
// UNE INSTRUCTION PAR LIGNE. C'est ce qui permet de le relire sans analyseur SQL.
class DatabaseDump
{
    /** Dernière ligne du fichier : son absence signale un export interrompu. */
    public const END = '-- Fin de la sauvegarde';

    /** Connexion à part : l'export règle sa session, et ne doit rien changer à celle de l'application. */
    private const CONNECTION = 'club_backup';

    private const BATCH_BYTES = 512 * 1024;

    /** @return array{engine: string, version: string, tables: array<string, int>} tables → nombre de lignes */
    public function write(string $path): array
    {
        return $this->withPdo(function (PDO $pdo) use ($path) {
            $out = @fopen($path, 'wb');

            if ($out === false) {
                throw new RuntimeException("Impossible d'écrire {$path}.");
            }

            try {
                // Une même photo de la base pour toutes les tables, même si le site est ouvert.
                $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

                $this->put($out, "-- Sauvegarde Club'O'Clock du ".date('Y-m-d H:i:s').' UTC');
                $this->put($out, 'SET NAMES utf8mb4;');
                $this->put($out, "SET TIME_ZONE = '+00:00';");
                $this->put($out, "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';");
                $this->put($out, 'SET FOREIGN_KEY_CHECKS = 0;');
                $this->put($out, 'SET UNIQUE_CHECKS = 0;');

                $tables = [];

                foreach ($this->tables($pdo) as $table) {
                    $tables[$table] = $this->writeTable($pdo, $out, $table);
                }

                $this->put($out, 'SET UNIQUE_CHECKS = 1;');
                $this->put($out, 'SET FOREIGN_KEY_CHECKS = 1;');
                $this->put($out, self::END);
                $pdo->exec('COMMIT');
            } finally {
                $closed = fclose($out);
            }

            if (! $closed) {
                throw new RuntimeException('Écriture interrompue : espace disque insuffisant ?');
            }

            return [...$this->server($pdo), 'tables' => $tables];
        });
    }

    /**
     * Remet la base dans l'état du fichier : les tables qu'il contient sont recréées, celles qu'il ne
     * contient pas sont supprimées. Sans cela, une table née d'une migration annulée ferait échouer
     * la même migration la fois suivante.
     */
    public function load(string $path): void
    {
        $this->withPdo(function (PDO $pdo) use ($path) {
            $in = @fopen($path, 'rb');

            if ($in === false) {
                throw new RuntimeException("Impossible de lire {$path}.");
            }

            try {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

                foreach ($this->tables($pdo) as $table) {
                    $pdo->exec('DROP TABLE '.$this->name($table));
                }

                while (($line = fgets($in)) !== false) {
                    $line = trim($line);

                    if ($line !== '' && ! str_starts_with($line, '--')) {
                        $pdo->exec($line);
                    }
                }
            } finally {
                fclose($in);
            }
        });
    }

    /** @return list<string> tables de la base en service */
    public function currentTables(): array
    {
        return $this->withPdo(fn (PDO $pdo) => $this->tables($pdo));
    }

    public function engine(): string
    {
        return $this->withPdo(fn (PDO $pdo) => $this->server($pdo)['engine']);
    }

    /** @param  resource  $out */
    private function writeTable(PDO $pdo, $out, string $table): int
    {
        $create = $pdo->query('SHOW CREATE TABLE '.$this->name($table))->fetch(PDO::FETCH_NUM)[1];
        // Les retours à la ligne d'un commentaire ou d'un défaut sont déjà échappés par le serveur :
        // ceux qui restent ne sont que de la mise en page.
        $this->put($out, 'DROP TABLE IF EXISTS '.$this->name($table).';');
        $this->put($out, str_replace(["\r", "\n"], ' ', $create).';');

        $columns = $this->columns($pdo, $table);
        $head = 'INSERT INTO '.$this->name($table).' ('.implode(', ', array_map($this->name(...), array_keys($columns))).') VALUES ';
        $rows = $pdo->query('SELECT '.implode(', ', array_map($this->name(...), array_keys($columns))).' FROM '.$this->name($table));
        $binary = array_values($columns);
        $batch = '';
        $count = 0;

        while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
            $values = [];

            foreach ($row as $i => $value) {
                $values[] = match (true) {
                    $value === null => 'NULL',
                    $binary[$i] => $value === '' ? "''" : '0x'.bin2hex($value),
                    // quote() échappe aussi les retours à la ligne : l'instruction tient sur une ligne.
                    default => $pdo->quote($value),
                };
            }

            $batch .= ($batch === '' ? $head : ', ').'('.implode(', ', $values).')';
            $count++;

            if (strlen($batch) >= self::BATCH_BYTES) {
                $this->put($out, $batch.';');
                $batch = '';
            }
        }

        $rows->closeCursor();

        if ($batch !== '') {
            $this->put($out, $batch.';');
        }

        return $count;
    }

    /** @return list<string> */
    private function tables(PDO $pdo): array
    {
        return $pdo->query(
            "select table_name from information_schema.tables where table_schema = database() and table_type = 'BASE TABLE' order by table_name"
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return array<string, bool> colonne → contenu binaire ? Les colonnes calculées sont écartées. */
    private function columns(PDO $pdo, string $table): array
    {
        $query = $pdo->prepare(
            'select column_name, data_type, extra from information_schema.columns where table_schema = database() and table_name = ? order by ordinal_position'
        );
        $query->execute([$table]);
        $columns = [];

        foreach ($query->fetchAll(PDO::FETCH_NUM) as [$name, $type, $extra]) {
            // « DEFAULT_GENERATED » (MySQL) désigne un simple défaut calculé, à ne pas confondre.
            if (preg_match('/\b(VIRTUAL|STORED|PERSISTENT) GENERATED\b/i', (string) $extra) !== 1) {
                $columns[$name] = preg_match('/binary|blob|^bit$/i', (string) $type) === 1;
            }
        }

        return $columns;
    }

    /** @return array{engine: string, version: string} */
    private function server(PDO $pdo): array
    {
        $version = (string) $pdo->query('select version()')->fetchColumn();

        return ['engine' => stripos($version, 'mariadb') !== false ? 'mariadb' : 'mysql', 'version' => $version];
    }

    private function name(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }

    /** @param  resource  $out */
    private function put($out, string $line): void
    {
        if (@fwrite($out, $line."\n") !== strlen($line) + 1) {
            throw new RuntimeException('Écriture interrompue : espace disque insuffisant ?');
        }
    }

    /**
     * @template T
     *
     * @param  callable(PDO): T  $work
     * @return T
     */
    private function withPdo(callable $work): mixed
    {
        config(['database.connections.'.self::CONNECTION => config('database.connections.'.config('database.default'))]);
        DB::purge(self::CONNECTION);

        try {
            $pdo = DB::connection(self::CONNECTION)->getPdo();
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            // Valeurs rendues telles que le serveur les écrit, et lues au fil de l'eau.
            $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
            $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
            $pdo->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, false);

            return $work($pdo);
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RuntimeException('Base de données : '.$e->getMessage(), 0, $e);
        } finally {
            DB::purge(self::CONNECTION);
        }
    }
}
