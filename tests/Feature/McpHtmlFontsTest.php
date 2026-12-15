<?php

namespace Tests\Feature;

use App\Mcp\Servers\LedDisplayServer;
use App\Mcp\Tools\DisplaySendHtmlTool;
use App\Mcp\Tools\InvokeDeviceCommandTool;
use App\Mcp\Tools\ListFontsTool;
use App\Models\Device;
use App\Models\User;
use App\Services\DevicePermissionService;
use App\Services\DisplayHtmlRenderer;
use App\Services\DisplayPayload;
use App\Services\FontLibrary;
use App\Services\HtmlRendering;
use App\Services\MqttPublisher;
use App\Support\DeviceCapabilityCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;

class McpHtmlFontsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Device $device;

    /** @var list<array<string, mixed>> */
    private array $published = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->user = User::factory()->create();
        $this->device = Device::factory()->create(['type' => 'led_display']);
        app(DevicePermissionService::class)->grant($this->user, $this->device, $this->device->commandNames());

        $this->mock(MqttPublisher::class, function (MockInterface $mock): void {
            $mock->shouldReceive('publish')->andReturnUsing(function (string $topic, DisplayPayload $payload): void {
                $this->published[] = $payload->toArray();
            });
            $mock->shouldReceive('publishRaw')->andReturnUsing(function (string $topic, string $message): void {
                $this->published[] = json_decode($message, true);
            });
        });
    }

    public function test_list_fonts_gives_builtin_and_library_names(): void
    {
        app(FontLibrary::class)->add('Horloge', 'OTTO police');

        LedDisplayServer::actingAs($this->user)->tool(ListFontsTool::class)
            ->assertOk()
            ->assertSee(['"sans-bold"', 'DejaVu Sans Mono', '"name":"Horloge"']);
    }

    public function test_html_is_sent_with_its_zones_and_a_preview(): void
    {
        $this->fakeRendering(pages: 2, zones: [['text' => '{time}', 'x' => 1, 'baseline' => 20, 'width' => 50, 'size' => 20, 'color' => [255, 255, 255], 'font' => 'sans-bold', 'align' => 'left', 'page' => 1]]);

        $response = $this->sendHtml(['html' => '<p>Il est {time}</p>', 'duration' => 5]);

        $response->assertOk()->assertSee(['"pages":2', '"live_zones":1', '"preview_images":2']);
        $this->assertCount(1, $this->published);
        $this->assertSame('image', $this->published[0]['type']);
        $this->assertCount(2, $this->published[0]['images']);
        $this->assertSame(5, $this->published[0]['duration']);
        $this->assertSame(1, $this->published[0]['zones'][0]['page']);
    }

    public function test_preview_only_sends_nothing(): void
    {
        $this->fakeRendering(pages: 1);

        $this->sendHtml(['html' => '<p>Essai</p>', 'preview_only' => true])
            ->assertOk()
            ->assertSee(['rien n\'a été envoyé', '"preview_images":1']);
        $this->assertSame([], $this->published);
    }

    public function test_html_needs_permission_before_rendering(): void
    {
        $other = Device::factory()->create(['type' => 'led_display']);
        $this->mock(DisplayHtmlRenderer::class)->shouldNotReceive('render');

        LedDisplayServer::actingAs($this->user)->tool(DisplaySendHtmlTool::class, ['device_id' => $other->id, 'html' => '<p>x</p>'])
            ->assertHasErrors();
        $this->assertSame([], $this->published);
    }

    public function test_refused_html_is_explained(): void
    {
        $this->mock(DisplayHtmlRenderer::class)->shouldReceive('render')->andThrow(new \RuntimeException('HTML trop complexe.'));

        $this->sendHtml(['html' => '<p>x</p>'])->assertHasErrors(['HTML trop complexe.']);
        $this->assertSame([], $this->published);
    }

    public function test_generic_text_command_accepts_a_library_font(): void
    {
        $font = app(FontLibrary::class)->add('FingerPaint', 'OTTO police');
        // Capabilities enregistrées sur l'écran, avec la liste de polices d'avant la bibliothèque
        $this->device->forceFill(['capabilities' => DeviceCapabilityCatalog::ledDisplay()])->save();
        $invoke = fn (string $font) => LedDisplayServer::actingAs($this->user)->tool(InvokeDeviceCommandTool::class, [
            'device_id' => $this->device->id, 'command' => 'text', 'params' => ['text' => '{time}', 'font' => $font],
        ]);

        $invoke('fingerpaint')->assertOk();
        $this->assertSame(['FingerPaint', $font->url()], [$this->published[0]['font'], $this->published[0]['font_url']]);

        $invoke('mono')->assertOk();
        $this->assertSame('mono', $this->published[1]['font']);
        $this->assertArrayNotHasKey('font_url', $this->published[1]);

        $invoke('Inconnue')->assertHasErrors();
        $this->assertCount(2, $this->published);
    }

    public function test_real_html_preview_through_mcp(): void
    {
        if (! is_file('/opt/weasyprint/bin/python')) {
            $this->markTestSkipped('WeasyPrint absent (présent dans l\'image Docker).');
        }

        $this->sendHtml(['html' => '<p style="color:#fc0">Il est {time:%H:%M:%S}</p>', 'preview_only' => true])
            ->assertOk()
            ->assertSee(['"pages":1', '"live_zones":1', '"fonts":["sans-bold"]']);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function sendHtml(array $arguments): mixed
    {
        return LedDisplayServer::actingAs($this->user)->tool(DisplaySendHtmlTool::class, ['device_id' => $this->device->id] + $arguments);
    }

    /**
     * @param  list<array<string, mixed>>  $zones
     */
    private function fakeRendering(int $pages, array $zones = []): void
    {
        $png = function (int $red): string {
            $image = imagecreatetruecolor(448, 128);
            imagefill($image, 0, 0, $red << 16);
            ob_start();
            imagepng($image);

            return (string) ob_get_clean();
        };
        $images = array_map($png, range(1, $pages));
        $rendering = new HtmlRendering($images, $zones, $zones === [] ? [] : $images);
        $this->mock(DisplayHtmlRenderer::class)->shouldReceive('render')->andReturn($rendering);
    }
}
