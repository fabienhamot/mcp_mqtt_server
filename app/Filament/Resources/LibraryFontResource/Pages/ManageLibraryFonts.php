<?php

namespace App\Filament\Resources\LibraryFontResource\Pages;

use App\Filament\Resources\LibraryFontResource;
use Filament\Actions;
use Filament\Resources\Pages\ManageRecords;

class ManageLibraryFonts extends ManageRecords
{
    protected static string $resource = LibraryFontResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label('Ajouter une police')
                ->modalHeading('Ajouter une police')
                ->modalSubmitActionLabel('Ajouter')
                ->createAnother(false)
                ->successNotificationTitle('Police ajoutée')
                ->form(LibraryFontResource::createForm())
                ->using(fn (array $data, Actions\CreateAction $action) => LibraryFontResource::createFont($data, $action)),
        ];
    }
}
