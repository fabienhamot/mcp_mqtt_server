<?php

namespace App\Services;

use App\Enums\DisplayAction;
use App\Enums\DisplayFont;
use App\Enums\DisplayPriority;
use App\Enums\ImageFit;
use App\Enums\ImagePosition;
use App\Models\LibraryFont;
use InvalidArgumentException;

/**
 * Payload MQTT strictement conforme au contrat Raspberry Pi :
 * {"type":"text"|"image"|"color"|"clear","content":"...","duration"?:int,"priority":"normal"|"high"}
 * type=text accepte aussi "font_size"?:int, "font"?:string (+ "font_url" pour une police de la bibliothèque) et "color"?:[r,g,b] ; type=image accepte
 * "fit"?:string, "position"?:string, "background"?:[r,g,b] et "images"?:[url, …] (en boucle, duration secondes chacune). Absents, le Pi applique son config.yaml.
 */
final class DisplayPayload
{
    public const MIN_FONT_SIZE = 8;

    public const MAX_FONT_SIZE = 128;

    /** Limite du Pi pour une suite d'images. */
    public const MAX_IMAGES = 20;

    private function __construct(
        public readonly DisplayAction $type,
        public readonly string $content,
        public readonly ?int $duration = null,
        public readonly DisplayPriority $priority = DisplayPriority::Normal,
        public readonly ?int $fontSize = null,
        public readonly DisplayFont|LibraryFont|null $font = null,
        /** @var array{int, int, int}|null */
        public readonly ?array $textColor = null,
        public readonly ?ImageFit $fit = null,
        public readonly ?ImagePosition $position = null,
        /** @var array{int, int, int}|null */
        public readonly ?array $background = null,
        /** @var list<string> adresses d'une suite en boucle, vide pour une seule image */
        public readonly array $images = [],
        /** @var list<array<string, mixed>> textes à macros que le Pi écrit sur les images (page = rang dans la suite) */
        public readonly array $zones = [],
    ) {
        if (! in_array($type, [DisplayAction::Text, DisplayAction::Image, DisplayAction::Color, DisplayAction::Clear], true)) {
            throw new InvalidArgumentException("Type MQTT non supporté : {$type->value}");
        }

        if ($duration !== null && $duration < 0) {
            throw new InvalidArgumentException('duration doit être un entier >= 0.');
        }

        if ($fontSize !== null && ($fontSize < self::MIN_FONT_SIZE || $fontSize > self::MAX_FONT_SIZE)) {
            throw new InvalidArgumentException(
                'font_size doit être compris entre '.self::MIN_FONT_SIZE.' et '.self::MAX_FONT_SIZE.'.'
            );
        }
    }

    public static function text(
        string $text,
        ?int $duration = null,
        DisplayPriority $priority = DisplayPriority::Normal,
        ?int $fontSize = null,
        DisplayFont|LibraryFont|null $font = null,
        ?string $color = null,
    ): self {
        $text = trim($text);

        if ($text === '') {
            throw new InvalidArgumentException('Le texte à afficher ne peut pas être vide.');
        }

        return new self(DisplayAction::Text, $text, $duration, $priority, $fontSize, $font, self::parseColor($color));
    }

    public static function image(
        string $imageUrl,
        ?int $duration = null,
        DisplayPriority $priority = DisplayPriority::Normal,
        ?ImageFit $fit = null,
        ?ImagePosition $position = null,
        ?string $background = null,
        array $zones = [],
    ): self {
        if (! preg_match('#^https?://#i', $imageUrl)) {
            throw new InvalidArgumentException('image_url doit être une URL http(s).');
        }

        return new self(
            DisplayAction::Image,
            $imageUrl,
            $duration,
            $priority,
            fit: $fit,
            position: $position,
            background: self::parseColor($background),
            zones: $zones,
        );
    }

    /**
     * Images affichées en boucle jusqu'au prochain message, $duration secondes chacune.
     *
     * @param  list<string>  $imageUrls
     * @param  list<array<string, mixed>>  $zones
     */
    public static function slideshow(
        array $imageUrls,
        int $duration,
        DisplayPriority $priority = DisplayPriority::Normal,
        ?ImageFit $fit = null,
        ?ImagePosition $position = null,
        ?string $background = null,
        array $zones = [],
    ): self {
        if (count($imageUrls) < 2 || count($imageUrls) > self::MAX_IMAGES) {
            throw new InvalidArgumentException('Une suite contient de 2 à '.self::MAX_IMAGES.' images.');
        }

        foreach ($imageUrls as $imageUrl) {
            if (! preg_match('#^https?://#i', $imageUrl)) {
                throw new InvalidArgumentException('image_urls doit contenir des URL http(s).');
            }
        }

        return new self(
            DisplayAction::Image,
            // Un Pi pas encore mis à jour ignore « images » et affiche celle-ci
            $imageUrls[0],
            $duration,
            $priority,
            fit: $fit,
            position: $position,
            background: self::parseColor($background),
            zones: $zones,
            images: $imageUrls,
        );
    }

    public static function color(string $color, ?int $duration = null): self
    {
        $color = trim($color);

        if (! self::isValidColor($color)) {
            throw new InvalidArgumentException(
                'color doit être un hex (#RRGGBB / #RGB) ou "r,g,b" (0-255).'
            );
        }

        return new self(DisplayAction::Color, $color, $duration, DisplayPriority::Normal);
    }

    public static function clear(): self
    {
        return new self(DisplayAction::Clear, '', null, DisplayPriority::Normal);
    }

    public static function isValidColor(string $color): bool
    {
        if (preg_match('/^#([0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})$/', $color) === 1) {
            return true;
        }

        if (preg_match('/^(\d{1,3}),(\d{1,3}),(\d{1,3})$/', $color, $matches) === 1) {
            return (int) $matches[1] <= 255
                && (int) $matches[2] <= 255
                && (int) $matches[3] <= 255;
        }

        return false;
    }

    /**
     * @return array{int, int, int}|null
     */
    private static function parseColor(?string $color): ?array
    {
        $color = trim((string) $color);

        if ($color === '') {
            return null;
        }

        if (! self::isValidColor($color)) {
            throw new InvalidArgumentException(
                'color doit être un hex (#RRGGBB / #RGB) ou "r,g,b" (0-255).'
            );
        }

        if (! str_starts_with($color, '#')) {
            return array_map('intval', explode(',', $color));
        }

        $hex = substr($color, 1);
        $pairs = strlen($hex) === 3 ? array_map(fn (string $c): string => $c.$c, str_split($hex)) : str_split($hex, 2);

        return array_map('hexdec', $pairs);
    }

    /**
     * @return array{type: string, content: string, priority: string, duration?: int, font_size?: int, font?: string, color?: array{int, int, int}, fit?: string, position?: string, background?: array{int, int, int}, images?: list<string>}
     */
    public function toArray(): array
    {
        $payload = [
            'type' => $this->type->value,
            'content' => $this->content,
            'priority' => $this->priority->value,
        ];

        if ($this->duration !== null) {
            $payload['duration'] = $this->duration;
        }

        if ($this->fontSize !== null) {
            $payload['font_size'] = $this->fontSize;
        }

        if ($this->font instanceof DisplayFont) {
            $payload['font'] = $this->font->value;
        } elseif ($this->font instanceof LibraryFont) {
            // Le Pi télécharge la police, puis la garde
            $payload['font'] = $this->font->name;
            $payload['font_url'] = $this->font->url();
        }

        if ($this->textColor !== null) {
            $payload['color'] = $this->textColor;
        }

        if ($this->fit !== null) {
            $payload['fit'] = $this->fit->value;
        }

        if ($this->position !== null) {
            $payload['position'] = $this->position->value;
        }

        if ($this->background !== null) {
            $payload['background'] = $this->background;
        }

        if ($this->images !== []) {
            $payload['images'] = $this->images;
        }

        if ($this->zones !== []) {
            $payload['zones'] = $this->zones;
        }

        return $payload;
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
