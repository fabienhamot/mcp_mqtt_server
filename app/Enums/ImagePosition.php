<?php

namespace App\Enums;

/**
 * Placement de l'image, ou partie gardée avec ImageFit::Cover.
 */
enum ImagePosition: string
{
    /** Choix « réglage de l'écran » (config.yaml du Pi). */
    public const DEFAULT = 'default';

    case Center = 'center';
    case Top = 'top';
    case Bottom = 'bottom';
    case Left = 'left';
    case Right = 'right';

    /**
     * @return list<string>
     */
    public static function choices(): array
    {
        return [self::DEFAULT, ...array_column(self::cases(), 'value')];
    }
}
