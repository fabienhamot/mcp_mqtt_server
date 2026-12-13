<?php

namespace App\Services;

use App\Enums\ImageFit;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Héberge temporairement les images envoyées, pour que le Pi les télécharge.
 *
 * L'adresse est publique (le Pi n'a pas de compte) mais impossible à deviner,
 * et ne répond plus après HOURS heures.
 */
class DisplayImageStore
{
    public const HOURS = 24;

    private const DIRECTORY = 'display-images';

    public function __construct(
        private readonly DisplayImageConverter $converter,
    ) {}

    /**
     * @return string adresse de l'image à envoyer à l'écran
     *
     * @throws RuntimeException
     */
    public function store(string $bytes, ?ImageFit $fit = null): string
    {
        $extension = $this->converter->animationExtension($bytes);
        $image = $extension === null ? $this->converter->toPng($bytes, $fit) : $bytes;
        $this->deleteExpired();
        $name = Str::random(40).'.'.($extension ?? 'png');

        if (! $this->disk()->put($this->path($name), $image)) {
            throw new RuntimeException('L\'image n\'a pas pu être enregistrée sur le serveur.');
        }

        return route('display-images.show', ['name' => $name]);
    }

    public function find(string $name): ?string
    {
        $path = $this->path($name);

        if (! $this->disk()->exists($path) || $this->isExpired($path)) {
            return null;
        }

        return $this->disk()->get($path);
    }

    private function deleteExpired(): void
    {
        $this->disk()->delete(array_filter($this->disk()->files(self::DIRECTORY), $this->isExpired(...)));
    }

    private function isExpired(string $path): bool
    {
        return $this->disk()->lastModified($path) < now()->subHours(self::HOURS)->getTimestamp();
    }

    private function path(string $name): string
    {
        return self::DIRECTORY."/{$name}";
    }

    private function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
