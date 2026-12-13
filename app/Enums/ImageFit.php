<?php

namespace App\Enums;

/**
 * Cadrage d'une image sur l'écran LED.
 */
enum ImageFit: string
{
    /** Choix « réglage de l'écran » (config.yaml du Pi). */
    public const DEFAULT = 'default';

    case Contain = 'contain';
    case Cover = 'cover';
    case Stretch = 'stretch';
    case None = 'none';

    /**
     * @return list<string>
     */
    public static function choices(): array
    {
        return [self::DEFAULT, ...array_column(self::cases(), 'value')];
    }
}
