<?php

namespace App\Services;

/**
 * Résultat de DisplayHtmlRenderer : les pages à envoyer, et les zones où le Pi
 * écrit les macros ({time}…) à jour.
 */
final class HtmlRendering
{
    /**
     * @param  non-empty-list<string>  $pages  PNG envoyés, sans le texte des macros
     * @param  list<array<string, mixed>>  $zones  position et style de chaque macro
     * @param  list<string>  $previews  PNG de l'aperçu, avec une valeur d'exemple
     */
    public function __construct(
        public readonly array $pages,
        public readonly array $zones = [],
        public readonly array $previews = [],
    ) {}

    /**
     * @return non-empty-list<string>
     */
    public function previewPages(): array
    {
        return $this->previews !== [] ? $this->previews : $this->pages;
    }
}
