<?php

namespace App\Services;

use App\Enums\ImageFit;
use GdImage;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

/**
 * Transforme un fichier reçu (PNG, JPEG, GIF, WebP ou SVG) en PNG prêt pour l'écran.
 *
 * Les images fixes sont réencodées : le fichier d'origine et ses métadonnées
 * (position GPS d'une photo…) ne sont jamais publiés. Un GIF ou WebP animé est
 * transmis tel quel, car GD ne sait pas réécrire une animation.
 */
class DisplayImageConverter
{
    public const SCREEN_WIDTH = 448;

    public const SCREEN_HEIGHT = 128;

    /** Plus grand côté du PNG : il reste ainsi sous les 5 Mo acceptés par le Pi. */
    public const MAX_SIDE = 1024;

    public const MAX_BYTES = 12 * 1024 * 1024;

    public const MAX_SVG_BYTES = 1024 * 1024;

    /** Une image décodée occupe 4 octets par pixel (memory_limit = 256M). */
    private const MAX_PIXELS = 30_000_000;

    private const SVG_TIMEOUT = 10;

    /** Limites du Pi pour une animation, qu'il reçoit sans conversion. */
    private const MAX_ANIMATION_BYTES = 5 * 1024 * 1024;

    private const MAX_ANIMATION_PIXELS = 4_000_000;

    /**
     * Extension d'un GIF ou WebP animé, à envoyer tel quel ; null pour toute autre image.
     *
     * @return 'gif'|'webp'|null
     *
     * @throws RuntimeException animation trop lourde pour l'écran
     */
    public function animationExtension(string $bytes): ?string
    {
        $info = @getimagesizefromstring($bytes);

        $extension = match ($info[2] ?? null) {
            IMAGETYPE_GIF => $this->isAnimatedGif($bytes) ? 'gif' : null,
            IMAGETYPE_WEBP => $this->isAnimatedWebp($bytes) ? 'webp' : null,
            default => null,
        };

        if ($extension === null) {
            return null;
        }

        if (strlen($bytes) > self::MAX_ANIMATION_BYTES) {
            throw new RuntimeException('L\'animation dépasse 5 Mo.');
        }

        if ($info[0] * $info[1] > self::MAX_ANIMATION_PIXELS) {
            throw new RuntimeException('Animation trop grande : 4 millions de pixels maximum par image.');
        }

        return $extension;
    }

    /**
     * @throws RuntimeException fichier refusé, avec un message pour l'utilisateur
     */
    public function toPng(string $bytes, ?ImageFit $fit = null): string
    {
        if ($bytes === '') {
            throw new RuntimeException('Le fichier est vide.');
        }

        if (strlen($bytes) > self::MAX_BYTES) {
            throw new RuntimeException('Le fichier dépasse 12 Mo.');
        }

        return $this->isSvg($bytes) ? $this->svgToPng($bytes, $fit) : $this->rasterToPng($bytes);
    }

    private function isAnimatedGif(string $bytes): bool
    {
        // Bloc de contrôle précédant chaque image d'une animation
        return preg_match_all('/\x21\xF9\x04.{4}\x00[\x2C\x21]/s', $bytes) > 1;
    }

    private function isAnimatedWebp(string $bytes): bool
    {
        return substr($bytes, 12, 4) === 'VP8X' && (ord($bytes[20] ?? "\0") & 0x02) !== 0;
    }

    private function isSvg(string $bytes): bool
    {
        // Prologue XML, commentaires et doctype peuvent précéder la balise
        return preg_match('/^(?:\xEF\xBB\xBF)?\s*</', $bytes) === 1
            && preg_match('/<(?:\w+:)?svg[\s>]/i', substr($bytes, 0, 8192)) === 1;
    }

    private function svgToPng(string $svg, ?ImageFit $fit): string
    {
        if (strlen($svg) > self::MAX_SVG_BYTES) {
            throw new RuntimeException('Le SVG dépasse 1 Mo.');
        }

        if (stripos($svg, '<!ENTITY') !== false) {
            throw new RuntimeException('Les SVG contenant des entités XML ne sont pas acceptés.');
        }

        // Un SVG n'a pas de taille en pixels : « taille d'origine » devient « tient dans l'écran »
        [$width, $height] = $fit === ImageFit::None
            ? [self::SCREEN_WIDTH, self::SCREEN_HEIGHT]
            : [self::MAX_SIDE, self::MAX_SIDE];

        try {
            // Lu sur l'entrée standard, le SVG n'a pas d'adresse de base : librsvg
            // refuse alors de charger tout fichier ou adresse externe.
            $result = Process::timeout(self::SVG_TIMEOUT)->input($svg)->run([
                'rsvg-convert', '--format=png', '--keep-aspect-ratio',
                "--width={$width}", "--height={$height}",
            ]);
        } catch (Throwable $e) {
            report($e);

            throw new RuntimeException('La conversion du SVG a échoué ou pris trop de temps.');
        }

        if ($result->exitCode() === 127) {
            report(new RuntimeException('rsvg-convert est introuvable (paquet librsvg2-bin).'));

            throw new RuntimeException('La conversion des SVG n\'est pas installée sur le serveur.');
        }

        if (! $result->successful() || ! str_starts_with($result->output(), "\x89PNG")) {
            throw new RuntimeException('Le SVG est invalide.');
        }

        return $result->output();
    }

    private function rasterToPng(string $bytes): string
    {
        $info = @getimagesizefromstring($bytes);
        $types = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP];

        if ($info === false || ! in_array($info[2], $types, true)) {
            throw new RuntimeException('Format non reconnu : envoyez un PNG, JPEG, GIF, WebP ou SVG.');
        }

        if ($info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            throw new RuntimeException('Image trop grande : 30 millions de pixels maximum.');
        }

        $image = @imagecreatefromstring($bytes);

        if ($image === false) {
            throw new RuntimeException('Image illisible.');
        }

        // Réduire avant de tourner : la rotation crée une seconde copie en mémoire
        $image = $this->shrink($image);

        if ($info[2] === IMAGETYPE_JPEG) {
            $image = $this->applyOrientation($image, $bytes);
        }

        imagesavealpha($image, true);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function shrink(GdImage $image): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, self::MAX_SIDE / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        // Copie même sans réduction : convertit les palettes en couleurs vraies
        $copy = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($copy, false);
        imagefill($copy, 0, 0, imagecolorallocatealpha($copy, 0, 0, 0, 127));
        imagecopyresampled($copy, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        return $copy;
    }

    private function applyOrientation(GdImage $image, string $jpeg): GdImage
    {
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $jpeg);
        rewind($stream);
        $exif = @exif_read_data($stream);
        fclose($stream);

        $orientation = (int) ($exif['Orientation'] ?? 1);
        $angle = [3 => 180, 4 => 180, 5 => -90, 6 => -90, 7 => 90, 8 => 90][$orientation] ?? 0;

        if ($angle !== 0) {
            $image = imagerotate($image, $angle, 0);
        }

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        return $image;
    }
}
