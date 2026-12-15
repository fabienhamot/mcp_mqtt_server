<?php

namespace App\Mcp\Tools;

use App\Enums\DisplayAction;
use App\Enums\DisplayPriority;
use App\Mcp\Concerns\RespondsWithJson;
use App\Services\DevicePermissionService;
use App\Services\DisplayCommandService;
use App\Services\DisplayHtmlRenderer;
use App\Services\DisplayImageStore;
use App\Services\DisplayPayload;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use RuntimeException;
use Throwable;

#[Name('DisplaySendHtml')]
#[Description('Convertit du HTML en images de 448x128 px (WeasyPrint, comme le bouton HTML de l\'administration) et les affiche sur un écran LED ; avec preview_only, renvoie seulement l\'aperçu sans rien envoyer. Fond noir, texte blanc en gras 24px par défaut ; un contenu plus long est découpé en pages (20 au plus) qui tournent en boucle ; break-after: page force une page. Sans JavaScript ; images en « data: » seulement. Macros mises à jour chaque seconde par l\'écran : {time}, {date}, {weekday}, {month}, {year}, {countdown:2026-12-25 18:00}, avec un format strftime ({time:%H:%M:%S}) ; un nom en majuscule met une majuscule ({Weekday}). Polices : DejaVu Sans, Serif, Sans Mono, ou celles de ListFonts avec font-family: "Nom". La réponse contient les images d\'aperçu (heure d\'exemple pour les macros).')]
class DisplaySendHtmlTool extends Tool
{
    use RespondsWithJson;

    private const SLIDESHOW_SECONDS = 10;

    /** Images d'aperçu renvoyées au plus, pour ne pas alourdir la réponse */
    private const PREVIEW_IMAGES = 4;

    public function __construct(
        private readonly DisplayCommandService $commands,
        private readonly DevicePermissionService $permissions,
        private readonly DisplayHtmlRenderer $renderer,
        private readonly DisplayImageStore $images,
    ) {}

    public function handle(Request $request): Response|ResponseFactory
    {
        $user = $request->user();

        if ($user === null) {
            return Response::error('Authentification requise.');
        }

        $validated = $request->validate([
            'device_id' => ['required', 'integer', 'min:1'],
            'html' => ['required', 'string', 'max:'.DisplayHtmlRenderer::MAX_BYTES],
            // Limite du Pi, qui ignore le message au-delà
            'duration' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'priority' => ['nullable', 'string', 'in:normal,high'],
            'preview_only' => ['nullable', 'boolean'],
            'preview' => ['nullable', 'boolean'],
        ], [
            'html.required' => 'Indiquez le HTML à afficher.',
            'priority.in' => 'priority doit être "normal" ou "high".',
        ]);

        try {
            // Vérifié avant la conversion, qui coûte du temps de calcul
            $this->permissions->authorizeDevice($user, (int) $validated['device_id'], DisplayAction::Image);
            $rendering = $this->renderer->render($validated['html']);
            $pages = count($rendering->pages);
            $summary = [
                'ok' => true,
                'pages' => $pages,
                'live_zones' => count($rendering->zones),
                'fonts' => array_values(array_unique(array_column($rendering->zones, 'font'))),
            ];

            if ($validated['preview_only'] ?? false) {
                return $this->withPreview($summary + [
                    'message' => 'Aperçu seulement : rien n\'a été envoyé.',
                ], $rendering->previewPages(), true);
            }

            $urls = array_map(fn (string $png): string => $this->images->store($png), $rendering->pages);
            $duration = $validated['duration'] ?? null;
            $priority = DisplayPriority::from($validated['priority'] ?? DisplayPriority::Normal->value);
            $payload = $pages > 1
                ? DisplayPayload::slideshow($urls, $duration ?: self::SLIDESHOW_SECONDS, $priority, zones: $rendering->zones)
                : DisplayPayload::image($urls[0], $duration, $priority, zones: $rendering->zones);

            $result = $this->commands->send($user, (int) $validated['device_id'], $payload);

            return $this->withPreview($summary + [
                'message' => $pages > 1 ? "{$pages} pages publiées sur MQTT." : 'Page publiée sur MQTT.',
                'device_id' => $result['device']->id,
                'mqtt_topic' => $result['device']->mqtt_topic,
                'payload' => $result['payload'],
                'log_id' => $result['log_id'],
            ], $rendering->previewPages(), $validated['preview'] ?? true);
        } catch (RuntimeException $e) {
            return Response::error($e->getMessage());
        } catch (Throwable $e) {
            return Response::error('Échec publication MQTT : '.$e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  list<string>  $previews  PNG
     */
    private function withPreview(array $summary, array $previews, bool $images): Response|ResponseFactory
    {
        if (! $images) {
            return $this->jsonResponse($summary);
        }

        $shown = array_slice($previews, 0, self::PREVIEW_IMAGES);
        $summary['preview_images'] = count($shown);

        return Response::make([
            $this->jsonResponse($summary),
            ...array_map(fn (string $png): Response => Response::image($png), $shown),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'device_id' => $schema->integer()
                ->description('Identifiant du device LED.')
                ->required(),
            'html' => $schema->string()
                ->description('HTML à afficher (fragment ou page entière, avec <style> si besoin). Écran : 448x128 px.')
                ->required(),
            'duration' => $schema->integer()
                ->description('Durée d\'affichage en secondes (0 à 3600). Plusieurs pages : durée de chacune, '.self::SLIDESHOW_SECONDS.' par défaut. Une page sans durée reste jusqu\'au message suivant.'),
            'priority' => $schema->string()
                ->enum(['normal', 'high'])
                ->description('Priorité du message.')
                ->default('normal'),
            'preview_only' => $schema->boolean()
                ->description('true : convertit et renvoie l\'aperçu sans rien envoyer à l\'écran.')
                ->default(false),
            'preview' => $schema->boolean()
                ->description('Joindre les images d\'aperçu à la réponse (4 pages au plus).')
                ->default(true),
        ];
    }
}
