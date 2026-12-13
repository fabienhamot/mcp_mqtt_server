<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\RespondsWithJson;
use App\Enums\DisplayAction;
use App\Enums\DisplayPriority;
use App\Enums\ImageFit;
use App\Enums\ImagePosition;
use App\Services\DevicePermissionService;
use App\Services\DisplayCommandService;
use App\Services\DisplayImageConverter;
use App\Services\DisplayImageStore;
use App\Services\DisplayPayload;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use RuntimeException;
use Throwable;

#[Name('DisplaySendImage')]
#[Description('Affiche une image sur un écran LED via une URL http(s), ou un SVG fourni en texte (svg) que le serveur convertit. Publie {type:image, content:url, duration?, priority, fit?, position?, background?}. L\'écran fait 448x128 px (très large). PNG, JPEG, GIF ou WebP ; les GIF et WebP animés jouent en boucle jusqu\'à la fin de duration ou au message suivant. Avec image_urls (2 à 20 adresses), les images tournent en boucle, duration secondes chacune (10 par défaut), jusqu\'au prochain message. Sans fit, position ni background, l\'écran applique ses valeurs par défaut.')]
class DisplaySendImageTool extends Tool
{
    use RespondsWithJson;

    private const SLIDESHOW_SECONDS = 10;

    public function __construct(
        private readonly DisplayCommandService $commands,
        private readonly DevicePermissionService $permissions,
        private readonly DisplayImageStore $images,
    ) {}

    public function handle(Request $request): Response
    {
        $user = $request->user();

        if ($user === null) {
            return Response::error('Authentification requise.');
        }

        $validated = $request->validate([
            'device_id' => ['required', 'integer', 'min:1'],
            'image_url' => ['required_without_all:svg,image_urls', 'prohibits:svg,image_urls', 'nullable', 'url', 'regex:/^https?:\/\//i', 'max:2048'],
            'image_urls' => ['nullable', 'array', 'list', 'prohibits:svg', 'min:2', 'max:'.DisplayPayload::MAX_IMAGES],
            'image_urls.*' => ['required', 'string', 'url', 'regex:/^https?:\/\//i', 'max:2048'],
            'svg' => ['nullable', 'string', 'max:'.DisplayImageConverter::MAX_SVG_BYTES],
            'duration' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'priority' => ['nullable', 'string', 'in:normal,high'],
            'fit' => ['nullable', 'string', Rule::in(ImageFit::choices())],
            'position' => ['nullable', 'string', Rule::in(ImagePosition::choices())],
            'background' => ['nullable', 'string', 'max:32'],
        ], [
            'image_url.regex' => 'image_url doit être une URL http(s), jamais de binaire.',
            'image_url.required_without_all' => 'Indiquez image_url, image_urls ou svg.',
            'image_url.prohibits' => 'Indiquez image_url, image_urls ou svg, un seul à la fois.',
            'image_urls.prohibits' => 'Indiquez image_url, image_urls ou svg, un seul à la fois.',
            'fit.in' => 'fit doit être : '.implode(', ', ImageFit::choices()).'.',
            'position.in' => 'position doit être : '.implode(', ', ImagePosition::choices()).'.',
        ]);

        try {
            $priority = DisplayPriority::from($validated['priority'] ?? DisplayPriority::Normal->value);
            $fit = ImageFit::tryFrom($validated['fit'] ?? ImageFit::DEFAULT);
            $imageUrl = $validated['image_url'] ?? null;

            $imageUrls = $validated['image_urls'] ?? null;

            if ($imageUrl === null && $imageUrls === null) {
                // Vérifié avant la conversion, pour ne rien héberger sans permission
                $this->permissions->authorizeDevice($user, (int) $validated['device_id'], DisplayAction::Image);
                $imageUrl = $this->images->store($validated['svg'], $fit);
            }

            $duration = $validated['duration'] ?? null;
            $options = [
                $priority,
                $fit,
                ImagePosition::tryFrom($validated['position'] ?? ImagePosition::DEFAULT),
                $validated['background'] ?? null,
            ];
            $payload = $imageUrls !== null
                ? DisplayPayload::slideshow($imageUrls, $duration ?: self::SLIDESHOW_SECONDS, ...$options)
                : DisplayPayload::image($imageUrl, $duration, ...$options);

            $result = $this->commands->send($user, (int) $validated['device_id'], $payload);

            return $this->jsonResponse([
                'ok' => true,
                'message' => 'Image publiée sur MQTT.',
                'device_id' => $result['device']->id,
                'mqtt_topic' => $result['device']->mqtt_topic,
                'payload' => $result['payload'],
                'log_id' => $result['log_id'],
            ]);
        } catch (RuntimeException $e) {
            return Response::error($e->getMessage());
        } catch (Throwable $e) {
            return Response::error('Échec publication MQTT : '.$e->getMessage());
        }
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'device_id' => $schema->integer()
                ->description('Identifiant du device LED.')
                ->required(),
            'image_url' => $schema->string()
                ->description('URL http(s) de l\'image (PNG, JPEG, GIF ou WebP, jamais de binaire). Requis sans svg ni image_urls.'),
            'image_urls' => $schema->array()
                ->items($schema->string())
                ->description('2 à 20 URL http(s), à la place de image_url : les images tournent en boucle dans cet ordre, jusqu\'au prochain message.'),
            'svg' => $schema->string()
                ->description('Source SVG complète (<svg …>…</svg>), à la place de image_url. Idéal : viewBox="0 0 448 128". Sans image ni police externe ; fond transparent remplacé par background. Polices : DejaVu Sans, Serif et Sans Mono.'),
            'duration' => $schema->integer()
                ->description('Durée d\'affichage en secondes (optionnel). Avec image_urls : durée de chaque image.'),
            'fit' => $schema->string()
                ->enum(ImageFit::choices())
                ->description('Cadrage : contain (image entière, avec des bandes), cover (plein écran sans déformation, bords coupés), stretch (plein écran, déformée), none (taille d\'origine), default (réglage de l\'écran).')
                ->default(ImageFit::DEFAULT),
            'position' => $schema->string()
                ->enum(ImagePosition::choices())
                ->description('Où placer l\'image, ou quelle partie garder avec cover.')
                ->default(ImagePosition::DEFAULT),
            'background' => $schema->string()
                ->description('Couleur autour de l\'image et sous ses zones transparentes (optionnel) : #RRGGBB, #RGB ou r,g,b.'),
            'priority' => $schema->string()
                ->enum(['normal', 'high'])
                ->description('Priorité du message.')
                ->default('normal'),
        ];
    }
}
