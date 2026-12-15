<?php

namespace App\Mcp\Tools;

use App\Enums\DisplayFont;
use App\Enums\DisplayPriority;
use App\Mcp\Concerns\RespondsWithJson;
use App\Services\DisplayCommandService;
use App\Services\DisplayPayload;
use App\Services\FontLibrary;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use RuntimeException;
use Throwable;

#[Name('DisplaySendText')]
#[Description('Affiche un texte sur un écran LED. Publie un payload MQTT {type:text, content, duration?, priority, font_size?, font?, color?}. Sans font_size, font ni color, l\'écran applique ses valeurs par défaut.')]
#[IsIdempotent]
class DisplaySendTextTool extends Tool
{
    use RespondsWithJson;

    public function __construct(
        private readonly DisplayCommandService $commands,
    ) {}

    public function handle(Request $request): Response
    {
        $user = $request->user();

        if ($user === null) {
            return Response::error('Authentification requise.');
        }

        $validated = $request->validate([
            'device_id' => ['required', 'integer', 'min:1'],
            'text' => ['required', 'string', 'max:2048'],
            'color' => ['nullable', 'string', 'max:32'],
            'scroll' => ['nullable', 'boolean'],
            'duration' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'priority' => ['nullable', 'string', 'in:normal,high'],
            'font_size' => ['nullable', 'integer', 'between:'.DisplayPayload::MIN_FONT_SIZE.','.DisplayPayload::MAX_FONT_SIZE],
            'font' => ['nullable', 'string', 'max:64', function (string $attribute, mixed $value, \Closure $fail): void {
                if (DisplayFont::tryFrom((string) $value) === null && $value !== DisplayFont::DEFAULT && app(FontLibrary::class)->named((string) $value) === null) {
                    $fail('font doit être : '.implode(', ', DisplayFont::choices()).', ou le nom d\'une police de la bibliothèque.');
                }
            }],
        ], [
            'device_id.required' => 'Indiquez device_id (utilisez ListDevices pour le découvrir).',
            'text.required' => 'Indiquez le texte à afficher.',
            'priority.in' => 'priority doit être "normal" ou "high".',
            'font_size.between' => 'font_size doit être compris entre :min et :max.',
        ]);

        // scroll est accepté pour l'agent mais hors contrat MQTT :
        // seul le format strict {type,content,duration?,priority,font_size?,font?,color?} est publié.
        // TODO: si le firmware Pi ajoute scroll pour type=text, l'inclure ici.

        try {
            $priority = DisplayPriority::from($validated['priority'] ?? DisplayPriority::Normal->value);
            $payload = DisplayPayload::text(
                $validated['text'],
                $validated['duration'] ?? null,
                $priority,
                isset($validated['font_size']) ? (int) $validated['font_size'] : null,
                DisplayFont::tryFrom($validated['font'] ?? DisplayFont::DEFAULT) ?? app(FontLibrary::class)->named($validated['font'] ?? null),
                $validated['color'] ?? null,
            );

            $result = $this->commands->send($user, (int) $validated['device_id'], $payload);

            return $this->jsonResponse([
                'ok' => true,
                'message' => 'Texte publié sur MQTT.',
                'device_id' => $result['device']->id,
                'mqtt_topic' => $result['device']->mqtt_topic,
                'payload' => $result['payload'],
                'log_id' => $result['log_id'],
                'ignored_optional' => array_filter([
                    'scroll' => $validated['scroll'] ?? null,
                ]),
            ]);
        } catch (RuntimeException $e) {
            return Response::error($e->getMessage());
        } catch (Throwable $e) {
            return Response::error('Échec publication MQTT : '.$e->getMessage());
        }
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
            'text' => $schema->string()
                ->description('Texte à afficher sur l\'écran.')
                ->required(),
            'color' => $schema->string()
                ->description('Couleur du texte (optionnel) : #RRGGBB, #RGB ou r,g,b. Absent : couleur réglée sur l\'écran.'),
            'scroll' => $schema->boolean()
                ->description('Défilement optionnel (non publié MQTT pour l\'instant).'),
            'duration' => $schema->integer()
                ->description('Durée d\'affichage en secondes (optionnel).'),
            'font_size' => $schema->integer()
                ->min(DisplayPayload::MIN_FONT_SIZE)
                ->max(DisplayPayload::MAX_FONT_SIZE)
                ->description('Taille du texte en pixels (optionnel, l\'écran fait 128 px de haut). Absent : taille réglée sur l\'écran.'),
            'font' => $schema->string()
                ->description('Police (optionnel) : '.implode(', ', DisplayFont::choices()).', ou le nom d\'une police ajoutée dans la bibliothèque de l\'administration. "default" : police réglée sur l\'écran.')
                ->default(DisplayFont::DEFAULT),
            'priority' => $schema->string()
                ->enum(['normal', 'high'])
                ->description('Priorité du message.')
                ->default('normal'),
        ];
    }
}
