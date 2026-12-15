<?php

namespace App\Models;

use App\Services\FontLibrary;
use Illuminate\Database\Eloquent\Model;

/**
 * Police ajoutée dans l'administration : le serveur l'utilise pour le HTML,
 * le Pi la télécharge par son adresse.
 *
 * @property int $id
 * @property string $name
 * @property string $file
 * @property int $size
 */
class LibraryFont extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['name', 'file', 'size'];

    protected static function booted(): void
    {
        static::deleted(fn (self $font) => app(FontLibrary::class)->deleteFile($font->file));
    }

    public function url(): string
    {
        return route('display-fonts.show', ['file' => $this->file]);
    }

    public function path(): string
    {
        return app(FontLibrary::class)->path($this->file);
    }
}
