<?php

namespace App\Support\Install;

use Dotenv\Dotenv;
use RuntimeException;

// Lecture et réécriture du .env d'une instance, sans toucher à ce qu'on ne lui demande pas :
// commentaires, ordre des lignes et valeurs voisines ressortent à l'octet près.
//
// L'écriture passe par un fichier temporaire puis rename() : une coupure SSH ou un quota disque
// atteint au mauvais moment laisse l'ancien .env entier, jamais un .env tronqué.
class EnvFile
{
    private function __construct(
        private readonly string $path,
        private string $content,
    ) {}

    /** Lit `$path`, ou part du contenu de `$template` si le fichier n'existe pas encore. */
    public static function open(string $path, string $template): self
    {
        $source = is_file($path) ? $path : $template;
        $content = is_file($source) ? file_get_contents($source) : false;

        if ($content === false) {
            throw new RuntimeException("Fichier illisible : {$source}");
        }

        return new self($path, $content);
    }

    /** Valeur effective, guillemets retirés et ${VARIABLES} résolues. Chaîne vide si absente. */
    public function get(string $key): string
    {
        return (string) (Dotenv::parse($this->content)[$key] ?? '');
    }

    public function set(string $key, string $value): void
    {
        $line = $key.'='.self::quote($value);
        $pattern = '/^(?:export[ \t]+)?'.preg_quote($key, '/').'[ \t]*=[^\r\n]*/m';

        // Callback et non chaîne de remplacement : un mot de passe contenant « $1 » ou « \1 »
        // serait sinon interprété comme une référence de capture.
        $this->content = preg_match($pattern, $this->content) === 1
            ? (string) preg_replace_callback($pattern, fn () => $line, $this->content)
            : rtrim($this->content, "\r\n")."\n".$line."\n";

        // Relecture par le même analyseur que Laravel : mieux vaut s'arrêter ici qu'écrire un mot
        // de passe que l'application relirait de travers.
        if ($this->get($key) !== $value) {
            throw new RuntimeException("Impossible d'écrire {$key} dans le .env sans altérer sa valeur.");
        }
    }

    public function save(): void
    {
        // Un .env déployé en lien symbolique doit le rester : c'est sa cible qu'on réécrit.
        $target = is_link($this->path) ? (string) realpath($this->path) : $this->path;
        $mode = is_file($target) ? fileperms($target) & 0777 : 0600;
        $temporary = @tempnam(dirname($target), '.env.');

        // tempnam() se rabat en silence sur le dossier système si celui demandé est refusé.
        if ($temporary === false || realpath(dirname($temporary)) !== realpath(dirname($target))) {
            if ($temporary !== false) {
                @unlink($temporary);
            }

            throw new RuntimeException('Impossible d\'écrire dans '.dirname($target).'.');
        }

        $written = @file_put_contents($temporary, $this->content);

        if ($written !== strlen($this->content) || ! @chmod($temporary, $mode) || ! @rename($temporary, $target)) {
            @unlink($temporary);

            throw new RuntimeException("Impossible d'écrire {$target}.");
        }
    }

    private static function quote(string $value): string
    {
        if (preg_match('/^[A-Za-z0-9_.:\/@+=-]*$/', $value) === 1) {
            return $value;
        }

        return '"'.addcslashes($value, '\\"$').'"';
    }
}
