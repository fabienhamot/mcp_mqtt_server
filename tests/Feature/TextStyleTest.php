<?php

namespace Tests\Feature;

use App\Filament\Resources\DeviceResource\Pages\ListDevices;
use App\Mcp\Servers\LedDisplayServer;
use App\Mcp\Tools\DisplaySendTextTool;
use App\Mcp\Tools\InvokeDeviceCommandTool;
use App\Models\Device;
use App\Models\User;
use App\Services\DevicePermissionService;
use App\Services\DisplayPayload;
use App\Services\MqttPublisher;
use App\Support\DeviceCapabilityCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TextStyleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Device $device;

    /** @var array<string, mixed>|null */
    private ?array $published = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->device = Device::factory()->create(['type' => 'led_display']);
        app(DevicePermissionService::class)->grant($this->user, $this->device, $this->device->commandNames());

        $this->mock(MqttPublisher::class, function (MockInterface $mock): void {
            $mock->shouldReceive('publish')->andReturnUsing(function (string $topic, DisplayPayload $payload): void {
                $this->published = $payload->toArray();
            });
            $mock->shouldReceive('publishRaw')->andReturnUsing(function (string $topic, string $message): void {
                $this->published = json_decode($message, true);
            });
        });
    }

    public function test_send_text_publishes_font_and_size(): void
    {
        $this->sendText(['font_size' => 60, 'font' => 'mono-bold'])->assertOk();

        $this->assertSame(60, $this->published['font_size']);
        $this->assertSame('mono-bold', $this->published['font']);
    }

    #[DataProvider('colors')]
    public function test_send_text_publishes_color_as_rgb(string $color): void
    {
        $this->sendText(['color' => $color])->assertOk();

        $this->assertSame([255, 136, 0], $this->published['color']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function colors(): array
    {
        return ['hex' => ['#FF8800'], 'hex court' => ['#f80'], 'rgb' => ['255,136,0']];
    }

    /**
     * @param  array<string, mixed>  $params
     */
    #[DataProvider('defaults')]
    public function test_send_text_leaves_defaults_to_the_display(array $params): void
    {
        $this->sendText($params)->assertOk();

        $this->assertSame('Hello', $this->published['content']);
        $this->assertArrayNotHasKey('font_size', $this->published);
        $this->assertArrayNotHasKey('font', $this->published);
        $this->assertArrayNotHasKey('color', $this->published);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function defaults(): array
    {
        return ['absents' => [[]], 'default' => [['font' => 'default']]];
    }

    /**
     * @param  array<string, mixed>  $params
     */
    #[DataProvider('invalid')]
    public function test_send_text_rejects_invalid_values(array $params): void
    {
        $this->sendText($params)->assertHasErrors();

        $this->assertNull($this->published);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalid(): array
    {
        return [
            'trop petit' => [['font_size' => 7]],
            'trop grand' => [['font_size' => 129]],
            'police inconnue' => [['font' => 'comic']],
            'couleur inconnue' => [['color' => 'rouge']],
        ];
    }

    public function test_admin_form_sends_font_and_size(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(ListDevices::class)
            ->callTableAction('sendText', $this->device, [
                'text' => 'Hello', 'priority' => 'normal', 'font_size' => 40, 'font' => 'serif', 'color' => '#00ff00',
            ])
            ->assertHasNoTableActionErrors();
        $this->assertSame([40, 'serif'], [$this->published['font_size'], $this->published['font']]);
        $this->assertSame([0, 255, 0], $this->published['color']);

        Livewire::test(ListDevices::class)
            ->callTableAction('sendText', $this->device, ['text' => 'Hello', 'priority' => 'normal'])
            ->assertHasNoTableActionErrors();
        $this->assertArrayNotHasKey('font_size', $this->published);
        $this->assertArrayNotHasKey('font', $this->published);
        $this->assertArrayNotHasKey('color', $this->published);
    }

    public function test_existing_display_gets_the_new_params_once_migrated(): void
    {
        $old = DeviceCapabilityCatalog::ledDisplay();
        foreach (['font_size', 'font', 'color'] as $key) {
            unset($old['commands']['text']['params'][$key], $old['commands']['text']['payload'][$key]);
        }
        $old['commands']['text']['description'] = 'Description modifiée';
        $this->device->forceFill(['capabilities' => $old])->save();
        $relay = Device::factory()->create(['type' => 'relay', 'capabilities' => $old]);

        $migration = require database_path('migrations/2026_12_13_190000_add_text_style_params_to_led_display_devices.php');
        $migration->up();
        $migration->up();

        $expected = DeviceCapabilityCatalog::ledDisplay();
        $expected['commands']['text']['description'] = 'Description modifiée';
        $this->assertEquals($expected, $this->device->fresh()->capabilities);
        $this->assertEquals($old, $relay->fresh()->capabilities);

        // Ce qu'envoie l'app mobile quand on ne touche à rien
        LedDisplayServer::actingAs($this->user)->tool(InvokeDeviceCommandTool::class, [
            'device_id' => $this->device->id,
            'command' => 'text',
            'params' => ['text' => 'Hello', 'font_size' => '', 'font' => 'default', 'color' => ''],
        ])->assertOk();
        $this->assertArrayNotHasKey('color', $this->published);
        $this->assertArrayNotHasKey('font_size', $this->published);
        $this->assertSame('default', $this->published['font']);

        $invokeWithColor = fn (string $color) => LedDisplayServer::actingAs($this->user)->tool(InvokeDeviceCommandTool::class, [
            'device_id' => $this->device->id,
            'command' => 'text',
            'params' => ['text' => 'Hello', 'color' => $color],
        ]);
        $invokeWithColor('#0f0')->assertOk();
        $this->assertSame('#0f0', $this->published['color']);
        $invokeWithColor('rouge')->assertHasErrors();

        $migration->down();
        $this->assertEquals($old, $this->device->fresh()->capabilities);
        $this->assertSame(2, DB::table('devices')->count());
    }

    private function admin(): User
    {
        $this->user->forceFill(['is_admin' => true])->save();

        return $this->user;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function sendText(array $params): mixed
    {
        return LedDisplayServer::actingAs($this->user)->tool(DisplaySendTextTool::class, [
            'device_id' => $this->device->id,
            'text' => 'Hello',
            ...$params,
        ]);
    }
}
