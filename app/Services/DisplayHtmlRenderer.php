<?php

namespace App\Services;

use App\Models\LibraryFont;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

/**
 * Transforme du HTML en pages PNG de la taille de l'écran (docker/html/render.py).
 *
 * Le convertisseur n'exécute pas de JavaScript et ne charge ni fichier ni adresse.
 */
class DisplayHtmlRenderer
{
    public const MAX_BYTES = 1024 * 1024;

    private const PYTHON = '/opt/weasyprint/bin/python';

    private const SCRIPT = '/opt/weasyprint/render.py';

    /** Au-delà de la limite de calcul du script (15 s), pour qu'il s'arrête de lui-même. */
    private const TIMEOUT = 25;

    /** Clés d'une zone, comme le Pi les attend */
    private const ZONE_KEYS = ['text', 'x', 'baseline', 'width', 'size', 'color', 'font', 'font_url', 'align', 'page'];

    /**
     * @throws RuntimeException HTML refusé, avec un message pour l'utilisateur
     */
    public function render(string $html): HtmlRendering
    {
        if (trim($html) === '') {
            throw new RuntimeException('Le HTML est vide.');
        }

        if (strlen($html) > self::MAX_BYTES) {
            throw new RuntimeException('Le HTML dépasse 1 Mo.');
        }

        try {
            $result = Process::timeout(self::TIMEOUT)->input($html)->run([
                // -I : ignore les variables d'environnement et le dossier courant
                self::PYTHON, '-I', self::SCRIPT,
                (string) DisplayImageConverter::SCREEN_WIDTH,
                (string) DisplayImageConverter::SCREEN_HEIGHT,
                (string) DisplayPayload::MAX_IMAGES,
                // Pour l'exemple de l'aperçu ; le mur affiche l'heure du Pi
                (string) config('app.timezone'),
                json_encode($this->fontsUsedBy($html), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]);
        } catch (Throwable $e) {
            report($e);

            throw new RuntimeException('La conversion du HTML a échoué ou pris trop de temps.');
        }

        if ($result->exitCode() === 127) {
            report(new RuntimeException('WeasyPrint est introuvable (/opt/weasyprint).'));

            throw new RuntimeException('La conversion du HTML n\'est pas installée sur le serveur.');
        }

        $answer = $result->successful() ? json_decode($result->output(), true) : null;

        if (is_string($answer['error'] ?? null)) {
            throw new RuntimeException($answer['error']);
        }

        $pages = array_map(base64_decode(...), $answer['pages'] ?? []);
        $previews = array_map(base64_decode(...), $answer['previews'] ?? []);

        if ($pages === [] || ($previews !== [] && count($previews) !== count($pages))) {
            report(new RuntimeException('Conversion HTML : '.mb_substr($result->errorOutput(), -500)));

            throw new RuntimeException('Le HTML est trop complexe pour être converti.');
        }

        $zones = array_map(
            fn (array $zone): array => array_intersect_key($zone, array_flip(self::ZONE_KEYS)),
            array_values(array_filter($answer['zones'] ?? [], is_array(...))),
        );

        return new HtmlRendering(array_values($pages), $zones, array_values($previews));
    }

    /**
     * Polices de la bibliothèque dont le nom apparaît dans le HTML.
     *
     * @return list<array{name: string, path: string, url: string}>
     */
    private function fontsUsedBy(string $html): array
    {
        return LibraryFont::query()->orderBy('name')->get()
            ->filter(fn (LibraryFont $font): bool => mb_stripos($html, $font->name) !== false && is_file($font->path()))
            ->map(fn (LibraryFont $font): array => ['name' => $font->name, 'path' => $font->path(), 'url' => $font->url()])
            ->values()
            ->all();
    }
}
