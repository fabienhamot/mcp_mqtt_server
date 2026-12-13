<?php

namespace App\Enums;

/**
 * Polices connues du Raspberry Pi (src/renderers.py, FONTS).
 */
enum DisplayFont: string
{
    /** Choix « police réglée sur l'écran » (config.yaml du Pi). */
    public const DEFAULT = 'default';

    case Sans = 'sans';
    case SansBold = 'sans-bold';
    case Serif = 'serif';
    case SerifBold = 'serif-bold';
    case Mono = 'mono';
    case MonoBold = 'mono-bold';

    /**
     * @return list<string>
     */
    public static function choices(): array
    {
        return [self::DEFAULT, ...array_column(self::cases(), 'value')];
    }
}
