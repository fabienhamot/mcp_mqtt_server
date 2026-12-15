<?php

namespace App\Mcp\Tools;

use App\Enums\DisplayFont;
use App\Mcp\Concerns\RespondsWithJson;
use App\Models\LibraryFont;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('ListFonts')]
#[Description('Liste les polices utilisables sur les écrans LED : celles de l\'écran (DejaVu) et celles de la bibliothèque ajoutées dans l\'administration. Un nom s\'utilise dans font (DisplaySendText, commande text) ou dans font-family (DisplaySendHtml). Les polices s\'ajoutent dans l\'administration (page Polices), pas par MCP.')]
#[IsReadOnly]
class ListFontsTool extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request): Response
    {
        if ($request->user() === null) {
            return Response::error('Authentification requise.');
        }

        return $this->jsonResponse([
            'ok' => true,
            'builtin' => [
                'names' => DisplayFont::choices(),
                'html_families' => ['DejaVu Sans', 'DejaVu Serif', 'DejaVu Sans Mono'],
                'note' => '"default" : police réglée sur l\'écran. Dans le HTML, le texte est en gras par défaut ; font-weight: normal pour l\'enlever.',
            ],
            'library' => LibraryFont::query()->orderBy('name')->get()
                ->map(fn (LibraryFont $font): array => [
                    'name' => $font->name,
                    'size_kb' => (int) round($font->size / 1024),
                    'added_at' => $font->created_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
            'library_note' => 'Nom insensible à la casse. Une seule graisse par fichier : le gras ou l\'italique ne changent pas son dessin. Dans le HTML : font-family: "Nom".',
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
