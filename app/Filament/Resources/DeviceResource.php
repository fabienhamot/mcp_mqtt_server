<?php

namespace App\Filament\Resources;

use App\Enums\DisplayFont;
use App\Enums\DisplayPriority;
use App\Enums\ImageFit;
use App\Enums\ImagePosition;
use App\Filament\Resources\DeviceResource\Pages;
use App\Filament\Resources\DeviceResource\RelationManagers;
use App\Models\Device;
use App\Models\LibraryFont;
use App\Models\User;
use App\Services\DeviceCommandService;
use App\Services\DisplayCommandService;
use App\Services\DisplayHtmlRenderer;
use App\Services\DisplayImageConverter;
use App\Services\DisplayImageStore;
use App\Services\DisplayPayload;
use App\Services\HtmlRendering;
use App\Support\DeviceCapabilityCatalog;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;
use Throwable;

class DeviceResource extends Resource
{
    /** Durée de chaque image d'une suite, si aucune n'est indiquée. */
    private const SLIDESHOW_SECONDS = 10;

    protected static ?string $model = Device::class;

    protected static ?string $navigationIcon = 'heroicon-o-cpu-chip';

    protected static ?string $navigationGroup = 'Domotique';

    protected static ?string $modelLabel = 'dispositif';

    protected static ?string $pluralModelLabel = 'dispositifs';

    protected static ?int $navigationSort = 1;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->label('Nom')
                    ->required()
                    ->maxLength(255),
                Forms\Components\Select::make('type')
                    ->label('Type')
                    ->options([
                        'led_display' => 'Écran LED',
                        'relay' => 'Relais',
                        'generic' => 'Générique',
                    ])
                    ->default('led_display')
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (?string $state, Forms\Set $set): void {
                        $caps = match ($state) {
                            'led_display' => DeviceCapabilityCatalog::ledDisplay(),
                            'relay' => DeviceCapabilityCatalog::relayExample(),
                            default => DeviceCapabilityCatalog::empty(),
                        };
                        $set(
                            'capabilities_json',
                            json_encode(
                                ['commands' => $caps['commands']],
                                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                            )
                        );
                        $set('status_items', $caps['status_items'] ?? []);
                    }),
                Forms\Components\TextInput::make('mqtt_topic')
                    ->label('Topic MQTT (commandes)')
                    ->helperText('Ex. cmnd/tasmota_XXXXXX/POWER ou display/led/cuisine')
                    ->required()
                    ->unique(ignoreRecord: true)
                    ->maxLength(255),
                Forms\Components\TextInput::make('status_topic')
                    ->label('Topic statut (optionnel, legacy)')
                    ->helperText('Un seul topic (Tasmota STATE…). Préférer les éléments custom ci-dessous pour plusieurs états.')
                    ->maxLength(255),
                Forms\Components\Repeater::make('status_items')
                    ->label('Éléments d\'état (custom)')
                    ->helperText('Chaque élément écoute un topic MQTT et stocke la valeur dans status.{key}. Ex. porte Shelly : topic …/status/input:0, path=state, map true→open / false→closed.')
                    ->schema([
                        Forms\Components\TextInput::make('key')
                            ->label('Clé')
                            ->required()
                            ->maxLength(64)
                            ->helperText('ex. door, relay, online'),
                        Forms\Components\TextInput::make('label')
                            ->label('Libellé')
                            ->maxLength(255)
                            ->helperText('Affiché dans l\'app / admin'),
                        Forms\Components\TextInput::make('topic')
                            ->label('Topic MQTT')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('path')
                            ->label('Chemin JSON')
                            ->maxLength(255)
                            ->helperText('ex. state, output — vide = payload entier'),
                        Forms\Components\KeyValue::make('map')
                            ->label('Mapping valeurs')
                            ->keyLabel('Brut')
                            ->valueLabel('Affiché')
                            ->helperText('ex. true → open, false → closed')
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->default([])
                    ->collapsible()
                    ->itemLabel(fn (array $state): ?string => ($state['label'] ?? null) ?: ($state['key'] ?? null))
                    ->addActionLabel('Ajouter un élément d\'état')
                    ->columnSpanFull(),
                // Champs virtuels string-only : conversion JSON → array hors Livewire (mutateFormDataBeforeSave)
                Forms\Components\Textarea::make('capabilities_json')
                    ->label('Capabilities (JSON — commandes)')
                    ->helperText('Catalogue commands + params + payload. Les status_items se configurent dans le répéteur ci-dessus.')
                    ->rows(16)
                    ->required()
                    ->columnSpanFull()
                    ->default(fn (): string => json_encode(
                        ['commands' => DeviceCapabilityCatalog::ledDisplay()['commands']],
                        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    )),
                Forms\Components\Textarea::make('status_json')
                    ->label('Statut (JSON)')
                    ->helperText('État MQTT / dernières commandes.')
                    ->rows(8)
                    ->columnSpanFull()
                    ->default('{}'),
                Forms\Components\DateTimePicker::make('last_seen_at')
                    ->label('Dernière activité')
                    ->disabled()
                    ->dehydrated(false),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')->sortable(),
                Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('type')->badge(),
                Tables\Columns\TextColumn::make('mqtt_topic')->searchable()->copyable(),
                Tables\Columns\TextColumn::make('commands')
                    ->label('Commandes')
                    ->getStateUsing(fn (Device $record): string => implode(', ', $record->commandNames()) ?: '—')
                    ->wrap()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('connectivity')
                    ->label('Connexion')
                    ->badge()
                    ->getStateUsing(fn (Device $record): string => $record->connectivityLabel())
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'online' => 'En ligne',
                        'offline' => 'Hors ligne',
                        default => 'Jamais vu',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'online' => 'success',
                        'offline' => 'warning',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('last_seen_at')
                    ->label('Vu')
                    ->since()
                    ->placeholder('—')
                    ->sortable(),
                Tables\Columns\TextColumn::make('permissions_count')
                    ->counts('permissions')
                    ->label('Perms'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('type'),
            ])
            ->actions([
                Tables\Actions\Action::make('invoke')
                    ->label('Commande')
                    ->icon('heroicon-o-paper-airplane')
                    ->form(function (Device $record): array {
                        $names = $record->commandNames();

                        return [
                            Forms\Components\Select::make('command')
                                ->label('Commande')
                                ->options(collect($names)->mapWithKeys(fn (string $n) => [$n => $n])->all())
                                ->required()
                                ->live(),
                            Forms\Components\Textarea::make('params_json')
                                ->label('Params (JSON)')
                                ->helperText('Ex. {"text":"Hello","priority":"normal"} ou {"on":true}')
                                ->rows(4)
                                ->default('{}'),
                        ];
                    })
                    ->action(function (Device $record, array $data): void {
                        /** @var User $user */
                        $user = auth()->user();
                        $params = [];
                        if (! blank($data['params_json'] ?? null)) {
                            try {
                                $decoded = json_decode($data['params_json'], true, 512, JSON_THROW_ON_ERROR);
                                $params = is_array($decoded) ? $decoded : [];
                            } catch (Throwable $e) {
                                Notification::make()->title('JSON params invalide')->body($e->getMessage())->danger()->send();

                                return;
                            }
                        }

                        try {
                            $result = app(DeviceCommandService::class)->invoke(
                                $user,
                                $record->id,
                                (string) $data['command'],
                                $params,
                            );
                            Notification::make()
                                ->title('Commande publiée')
                                ->body("{$result['command']} → {$result['topic']} (log #{$result['log_id']})")
                                ->success()
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()->title('Échec')->body($e->getMessage())->danger()->send();
                        }
                    }),
                Tables\Actions\Action::make('sendText')
                    ->label('Texte')
                    ->icon('heroicon-o-chat-bubble-bottom-center-text')
                    ->visible(fn (Device $record): bool => in_array('text', $record->commandNames(), true))
                    ->form([
                        Forms\Components\Textarea::make('text')->required()->rows(2),
                        Forms\Components\TextInput::make('duration')->numeric()->minValue(0)->label('Durée (s)'),
                        Forms\Components\Select::make('priority')
                            ->options([
                                'normal' => 'normal',
                                'high' => 'high',
                            ])
                            ->default('normal'),
                        Forms\Components\TextInput::make('font_size')
                            ->integer()
                            ->minValue(DisplayPayload::MIN_FONT_SIZE)
                            ->maxValue(DisplayPayload::MAX_FONT_SIZE)
                            ->label('Taille')
                            ->placeholder('Par défaut (réglage de l\'écran)'),
                        Forms\Components\Select::make('font')
                            ->options(fn (): array => self::fontOptions())
                            ->label('Police')
                            ->placeholder('Par défaut (réglage de l\'écran)'),
                        Forms\Components\ColorPicker::make('color')
                            ->label('Couleur')
                            ->placeholder('Par défaut (réglage de l\'écran)'),
                    ])
                    ->action(function (Device $record, array $data): void {
                        self::sendPayload($record, DisplayPayload::text(
                            $data['text'],
                            isset($data['duration']) && $data['duration'] !== '' ? (int) $data['duration'] : null,
                            DisplayPriority::from($data['priority'] ?? 'normal'),
                            filled($data['font_size'] ?? null) ? (int) $data['font_size'] : null,
                            self::chosenFont($data['font'] ?? null),
                            $data['color'] ?? null,
                        ));
                    }),
                Tables\Actions\Action::make('sendImage')
                    ->label('Image')
                    ->icon('heroicon-o-photo')
                    ->visible(fn (Device $record): bool => in_array('image', $record->commandNames(), true))
                    ->form([
                        Forms\Components\FileUpload::make('files')
                            ->label('Fichiers')
                            ->helperText('PNG, JPEG, GIF, WebP ou SVG, 12 Mo maximum (5 Mo pour une animation). Écran : 448 × 128 pixels. Plusieurs images tournent en boucle jusqu\'au prochain message, dans cet ordre : faites-les glisser pour le changer.')
                            ->multiple()
                            ->reorderable()
                            ->appendFiles()
                            ->maxFiles(DisplayPayload::MAX_IMAGES)
                            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/svg+xml'])
                            ->maxSize(DisplayImageConverter::MAX_BYTES / 1024)
                            ->storeFiles(false),
                        Forms\Components\TextInput::make('image_url')
                            ->label('Adresse de l\'image')
                            ->helperText('PNG, JPEG, GIF ou WebP. Inutile si vous choisissez un fichier.')
                            ->requiredWithout('files')
                            ->url()
                            ->maxLength(2048),
                        Forms\Components\Select::make('fit')
                            ->label('Cadrage')
                            ->options([
                                ImageFit::Contain->value => 'Image entière',
                                ImageFit::Cover->value => 'Plein écran, bords coupés',
                                ImageFit::Stretch->value => 'Plein écran, déformée',
                                ImageFit::None->value => 'Taille d\'origine',
                            ])
                            ->placeholder('Par défaut (réglage de l\'écran)'),
                        Forms\Components\Select::make('position')
                            ->label('Position')
                            ->options([
                                ImagePosition::Center->value => 'Centre',
                                ImagePosition::Top->value => 'Haut',
                                ImagePosition::Bottom->value => 'Bas',
                                ImagePosition::Left->value => 'Gauche',
                                ImagePosition::Right->value => 'Droite',
                            ])
                            ->placeholder('Par défaut (réglage de l\'écran)'),
                        Forms\Components\ColorPicker::make('background')
                            ->label('Fond')
                            ->placeholder('Par défaut (réglage de l\'écran)'),
                        Forms\Components\TextInput::make('duration')
                            ->label('Durée par image (s)')
                            ->helperText('Plusieurs images sans durée : '.self::SLIDESHOW_SECONDS.' secondes chacune.')
                            ->integer()
                            ->minValue(0)
                            // Limite du Pi, qui ignore le message au-delà
                            ->maxValue(3600),
                        Forms\Components\Select::make('priority')
                            ->options(['normal' => 'normal', 'high' => 'high'])
                            ->default('normal'),
                    ])
                    ->action(function (Device $record, array $data, Tables\Actions\Action $action): void {
                        $fit = ImageFit::tryFrom((string) ($data['fit'] ?? ''));
                        $files = array_values($data['files'] ?? []);
                        $urls = $files === []
                            ? [$data['image_url']]
                            : array_map(fn (TemporaryUploadedFile $file): string => self::hostUploadedImage($file, $fit, $action), $files);
                        $duration = filled($data['duration'] ?? null) ? (int) $data['duration'] : null;

                        $options = [
                            DisplayPriority::from($data['priority'] ?? 'normal'),
                            $fit,
                            ImagePosition::tryFrom((string) ($data['position'] ?? '')),
                            $data['background'] ?? null,
                        ];

                        self::sendPayload($record, count($urls) > 1
                            ? DisplayPayload::slideshow($urls, $duration ?: self::SLIDESHOW_SECONDS, ...$options)
                            : DisplayPayload::image($urls[0], $duration, ...$options));
                    }),
                Tables\Actions\Action::make('sendHtml')
                    ->label('HTML')
                    ->icon('heroicon-o-code-bracket')
                    ->visible(fn (Device $record): bool => in_array('image', $record->commandNames(), true))
                    ->form([
                        Forms\Components\Textarea::make('html')
                            ->label('HTML')
                            ->helperText('Écran : 448 × 128 pixels. Un contenu trop long est découpé en pages, '.DisplayPayload::MAX_IMAGES.' au maximum. Sans JavaScript ; images en « data: » seulement. Macros mises à jour par l\'écran : {time}, {date}, {weekday}, {month}, {year}, {countdown:2026-12-25 18:00}.')
                            ->placeholder('<div style="text-align:center"><b style="color:#fc0; font-size:40px">Bienvenue</b><br>Il est {time}</div>')
                            ->required()
                            ->rows(8)
                            // Un aperçu qui ne correspond plus au texte serait trompeur
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Forms\Set $set) => $set('preview', null))
                            ->extraInputAttributes(['style' => 'font-family: monospace', 'spellcheck' => 'false'])
                            ->hintAction(
                                Forms\Components\Actions\Action::make('preview')
                                    ->label('Aperçu')
                                    ->icon('heroicon-o-eye')
                                    ->action(function (Forms\Get $get, Forms\Set $set, Forms\Components\Actions\Action $action): void {
                                        $set('preview', null);
                                        $rendering = self::renderHtml((string) $get('html'), $action);
                                        $set('preview', [
                                            'pages' => array_map(base64_encode(...), $rendering->previewPages()),
                                            'live' => $rendering->zones !== [],
                                        ]);
                                    }),
                            ),
                        Forms\Components\Placeholder::make('preview')
                            ->label('Aperçu')
                            ->visible(fn (Forms\Get $get): bool => filled($get('preview')))
                            ->content(fn (Forms\Get $get): HtmlString => self::previewPages((array) $get('preview'))),
                        Forms\Components\TextInput::make('duration')
                            ->label('Durée par page (s)')
                            ->helperText('Plusieurs pages sans durée : '.self::SLIDESHOW_SECONDS.' secondes chacune.')
                            ->integer()
                            ->minValue(0)
                            // Limite du Pi, qui ignore le message au-delà
                            ->maxValue(3600),
                        Forms\Components\Select::make('priority')
                            ->options(['normal' => 'normal', 'high' => 'high'])
                            ->default('normal'),
                    ])
                    ->action(function (Device $record, array $data, Tables\Actions\Action $action): void {
                        $store = app(DisplayImageStore::class);
                        $rendering = self::renderHtml($data['html'], $action);
                        $urls = array_map(fn (string $png): string => $store->store($png), $rendering->pages);
                        $duration = filled($data['duration'] ?? null) ? (int) $data['duration'] : null;
                        $priority = DisplayPriority::from($data['priority'] ?? 'normal');

                        self::sendPayload($record, count($urls) > 1
                            ? DisplayPayload::slideshow($urls, $duration ?: self::SLIDESHOW_SECONDS, $priority, zones: $rendering->zones)
                            : DisplayPayload::image($urls[0], $duration, $priority, zones: $rendering->zones));
                    }),
                Tables\Actions\Action::make('sendColor')
                    ->label('Couleur')
                    ->icon('heroicon-o-swatch')
                    ->visible(fn (Device $record): bool => in_array('color', $record->commandNames(), true))
                    ->form([
                        Forms\Components\TextInput::make('color')
                            ->required()
                            ->placeholder('#ff0000 ou 255,0,0'),
                        Forms\Components\TextInput::make('duration')->numeric()->minValue(0)->label('Durée (s)'),
                    ])
                    ->action(function (Device $record, array $data): void {
                        self::sendPayload($record, DisplayPayload::color(
                            $data['color'],
                            isset($data['duration']) && $data['duration'] !== '' ? (int) $data['duration'] : null,
                        ));
                    }),
                Tables\Actions\Action::make('clear')
                    ->label('Clear')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (Device $record): bool => in_array('clear', $record->commandNames(), true))
                    ->requiresConfirmation()
                    ->action(fn (Device $record) => self::sendPayload($record, DisplayPayload::clear())),
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\PermissionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDevices::route('/'),
            'create' => Pages\CreateDevice::route('/create'),
            'edit' => Pages\EditDevice::route('/{record}/edit'),
        ];
    }

    /**
     * Convertit et héberge le fichier choisi ; s'il est refusé, garde le formulaire ouvert.
     */
    private static function hostUploadedImage(
        TemporaryUploadedFile $file,
        ?ImageFit $fit,
        Tables\Actions\Action $action,
    ): string {
        try {
            return app(DisplayImageStore::class)->store((string) $file->get(), $fit);
        } catch (RuntimeException $e) {
            Notification::make()
                ->title('Image refusée')
                ->body(e($file->getClientOriginalName().' : '.$e->getMessage()))
                ->danger()
                ->send();
            $action->halt();
        }
    }

    /**
     * Convertit le HTML en pages PNG ; s'il est refusé, garde le formulaire ouvert.
     */
    private static function renderHtml(string $html, Tables\Actions\Action|Forms\Components\Actions\Action $action): HtmlRendering
    {
        try {
            return app(DisplayHtmlRenderer::class)->render($html);
        } catch (RuntimeException $e) {
            Notification::make()->title('HTML refusé')->body(e($e->getMessage()))->danger()->send();
            $action->halt();
        }
    }

    /**
     * @param  array<mixed>  $preview  pages (PNG en base64) et live (macros présentes)
     */
    private static function previewPages(array $preview): HtmlString
    {
        $images = ($preview['live'] ?? false)
            ? '<p style="margin-bottom:8px; font-size:0.875rem; opacity:0.8">Heure d\'exemple : l\'écran affiche la sienne et la met à jour.</p>'
            : '';

        foreach (array_values((array) ($preview['pages'] ?? [])) as $index => $page) {
            $images .= '<img src="data:image/png;base64,'.e((string) $page).'" alt="Page '.($index + 1)
                .'" style="display:block; width:100%; max-width:448px; margin-bottom:8px; border:1px solid #71717a">';
        }

        return new HtmlString($images);
    }

    /**
     * Polices de l'écran, puis celles de la bibliothèque (clé « library:id »).
     *
     * @return array<string, array<string, string>>
     */
    private static function fontOptions(): array
    {
        $builtIn = array_column(DisplayFont::cases(), 'value');
        $options = ['Écran' => array_combine($builtIn, $builtIn)];
        $library = LibraryFont::query()->orderBy('name')->pluck('name', 'id');

        if ($library->isNotEmpty()) {
            $options['Bibliothèque'] = $library->mapWithKeys(fn (string $name, int $id): array => ["library:{$id}" => $name])->all();
        }

        return $options;
    }

    private static function chosenFont(?string $choice): DisplayFont|LibraryFont|null
    {
        if ($choice !== null && str_starts_with($choice, 'library:')) {
            return LibraryFont::query()->find((int) substr($choice, 8));
        }

        return DisplayFont::tryFrom((string) $choice);
    }

    private static function sendPayload(Device $device, DisplayPayload $payload): void
    {
        /** @var User $user */
        $user = auth()->user();

        try {
            $result = app(DisplayCommandService::class)->send($user, $device->id, $payload);
            Notification::make()
                ->title('Commande publiée sur MQTT')
                ->body("Topic {$result['device']->mqtt_topic} — log #{$result['log_id']}")
                ->success()
                ->send();
        } catch (Throwable $e) {
            Notification::make()
                ->title('Échec envoi')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }
}
