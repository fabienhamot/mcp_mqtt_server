<?php

namespace App\Services;

use App\Models\LibraryFont;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Fichiers des polices de la bibliothèque, servis au Pi sous leur empreinte.
 */
class FontLibrary
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** Lettres, chiffres, espaces, tirets : utilisable tel quel dans font-family */
    public const NAME_PATTERN = '/^[\p{L}\p{N}][\p{L}\p{N} _-]{0,63}$/u';

    private const DIRECTORY = 'display-fonts';

    /**
     * @throws RuntimeException fichier refusé, avec un message pour l'utilisateur
     */
    public function add(string $name, string $bytes): LibraryFont
    {
        $name = trim($name);

        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new RuntimeException('Nom invalide : lettres, chiffres, espaces et tirets, 64 caractères au plus.');
        }

        if (LibraryFont::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            throw new RuntimeException('Une police porte déjà ce nom.');
        }

        if (strlen($bytes) > self::MAX_BYTES) {
            throw new RuntimeException('La police dépasse 5 Mo.');
        }

        $extension = match (substr($bytes, 0, 4)) {
            "\x00\x01\x00\x00", 'true' => 'ttf',
            'OTTO' => 'otf',
            default => throw new RuntimeException('Format non reconnu : envoyez un fichier TTF ou OTF.'),
        };

        $file = hash('sha256', $bytes).'.'.$extension;

        if (LibraryFont::query()->where('file', $file)->exists()) {
            throw new RuntimeException('Cette police est déjà dans la bibliothèque.');
        }

        if (! Storage::disk('local')->put(self::DIRECTORY."/{$file}", $bytes)) {
            throw new RuntimeException('La police n\'a pas pu être enregistrée sur le serveur.');
        }

        return LibraryFont::query()->create(['name' => $name, 'file' => $file, 'size' => strlen($bytes)]);
    }

    public function find(string $file): ?string
    {
        $path = self::DIRECTORY."/{$file}";

        return Storage::disk('local')->exists($path) ? Storage::disk('local')->get($path) : null;
    }

    public function path(string $file): string
    {
        return Storage::disk('local')->path(self::DIRECTORY."/{$file}");
    }

    public function deleteFile(string $file): void
    {
        Storage::disk('local')->delete(self::DIRECTORY."/{$file}");
    }

    public function named(?string $name): ?LibraryFont
    {
        return $name === null ? null : LibraryFont::query()->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])->first();
    }
}
