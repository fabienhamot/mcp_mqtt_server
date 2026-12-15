<?php

namespace App\Filament\Resources;

use App\Filament\Resources\LibraryFontResource\Pages;
use App\Models\LibraryFont;
use App\Services\FontLibrary;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

class LibraryFontResource extends Resource
{
    protected static ?string $model = LibraryFont::class;

    protected static ?string $navigationIcon = 'heroicon-o-language';

    protected static ?string $navigationGroup = 'Domotique';

    protected static ?string $modelLabel = 'police';

    protected static ?string $pluralModelLabel = 'polices';

    protected static ?int $navigationSort = 2;

    private const SAMPLE = 'Il est 12:34 — Àéèç';

    /**
     * @return list<Forms\Components\Component>
     */
    public static function createForm(): array
    {
        return [
            Forms\Components\TextInput::make('name')
                ->label('Nom')
                ->helperText('Dans le HTML : font-family: "ce nom". Lettres, chiffres, espaces et tirets.')
                ->required()
                ->maxLength(64)
                ->regex(FontLibrary::NAME_PATTERN),
            Forms\Components\FileUpload::make('upload')
                ->label('Fichier')
                ->helperText('TTF ou OTF, 5 Mo maximum. Vérifiez que sa licence permet de l\'utiliser (licence OFL des polices Google Fonts, par exemple).')
                ->required()
                ->maxSize(FontLibrary::MAX_BYTES / 1024)
                ->storeFiles(false),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function createFont(array $data, Tables\Actions\Action|Action $action): LibraryFont
    {
        $upload = $data['upload'];
        $file = $upload instanceof TemporaryUploadedFile ? $upload : (is_array($upload) ? reset($upload) : null);

        try {
            if (! $file instanceof TemporaryUploadedFile) {
                throw new RuntimeException('Choisissez un fichier.');
            }

            return app(FontLibrary::class)->add((string) $data['name'], (string) $file->get());
        } catch (RuntimeException $e) {
            Notification::make()->title('Police refusée')->body(e($e->getMessage()))->danger()->send();
            $action->halt();
        }
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Nom')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('sample')
                    ->label('Aperçu')
                    ->state(fn (LibraryFont $record): HtmlString => self::sample($record)),
                Tables\Columns\TextColumn::make('size')
                    ->label('Taille')
                    ->formatStateUsing(fn (int $state): string => number_format($state / 1024, 0, ',', ' ').' Ko'),
                Tables\Columns\TextColumn::make('created_at')->label('Ajoutée le')->dateTime('d/m/Y H:i')->sortable(),
            ])
            ->defaultSort('name')
            ->actions([
                Tables\Actions\DeleteAction::make()
                    ->modalDescription('Les messages déjà affichés gardent la police jusqu\'au suivant ; ceux qui l\'utilisent ensuite prennent celle par défaut.'),
            ]);
    }

    /**
     * Texte d'exemple dessiné avec la police, comme sur l'écran (blanc sur noir).
     */
    private static function sample(LibraryFont $font): HtmlString
    {
        $image = imagecreatetruecolor(300, 40);
        imagefill($image, 0, 0, 0x000000);
        $drawn = is_file($font->path()) && @imagettftext($image, 18, 0, 6, 29, 0xFFFFFF, $font->path(), self::SAMPLE) !== false;

        if (! $drawn) {
            return new HtmlString('<span style="opacity:0.7">Illisible</span>');
        }

        ob_start();
        imagepng($image);

        return new HtmlString('<img alt="'.e(self::SAMPLE).'" style="height:40px" src="data:image/png;base64,'.base64_encode((string) ob_get_clean()).'">');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageLibraryFonts::route('/'),
        ];
    }
}
