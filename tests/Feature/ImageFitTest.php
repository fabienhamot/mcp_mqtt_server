<?php

namespace Tests\Feature;

use App\Filament\Resources\DeviceResource\Pages\ListDevices;
use App\Mcp\Servers\LedDisplayServer;
use App\Mcp\Tools\DisplaySendImageTool;
use App\Mcp\Tools\InvokeDeviceCommandTool;
use App\Models\Device;
use App\Models\User;
use App\Services\DisplayPayload;
use App\Services\MqttPublisher;
use App\Support\DeviceCapabilityCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ImageFitTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://example.com/photo';

    private User $user;

    private Device $device;

    /** @var array<string, mixed>|null */
    private ?array $published = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->user->forceFill(['is_admin' => true])->save();
        $this->device = Device::factory()->create(['type' => 'led_display']);

        $this->mock(MqttPublisher::class, function (MockInterface $mock): void {
            $mock->shouldReceive('publish')->andReturnUsing(function (string $topic, DisplayPayload $payload): void {
                $this->published = $payload->toArray();
            });
            $mock->shouldReceive('publishRaw')->andReturnUsing(function (string $topic, string $message): void {
                $this->published = json_decode($message, true);
            });
        });
    }

    public function test_send_image_publishes_framing(): void
    {
        $this->sendImage(['fit' => 'cover', 'position' => 'top', 'background' => '#f80'])->assertOk();

        $this->assertSame('cover', $this->published['fit']);
        $this->assertSame('top', $this->published['position']);
        $this->assertSame([255, 136, 0], $this->published['background']);
    }

    public function test_send_image_leaves_defaults_to_the_display(): void
    {
        $expected = ['type' => 'image', 'content' => self::URL, 'priority' => 'normal'];

        $this->sendImage([])->assertOk();
        $this->assertSame($expected, $this->published);

        $this->sendImage(['fit' => 'default', 'position' => 'default'])->assertOk();
        $this->assertSame($expected, $this->published);
    }

    #[TestWith(['fit', 'zoom'])]
    #[TestWith(['position', 'coin'])]
    #[TestWith(['background', 'vert'])]
    public function test_send_image_rejects_invalid_values(string $name, string $value): void
    {
        $this->sendImage([$name => $value])->assertHasErrors();

        $this->assertNull($this->published);
    }

    public function test_admin_form_sends_image(): void
    {
        $this->actingAs($this->user);

        Livewire::test(ListDevices::class)
            ->callTableAction('sendImage', $this->device, [
                'image_url' => self::URL, 'fit' => 'stretch', 'position' => 'left', 'background' => '#00ff00',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(
            ['stretch', 'left', [0, 255, 0]],
            [$this->published['fit'], $this->published['position'], $this->published['background']],
        );
    }

    public function test_existing_display_gets_the_new_params_once_migrated(): void
    {
        $old = DeviceCapabilityCatalog::ledDisplay();
        foreach (['fit', 'position', 'background'] as $key) {
            unset($old['commands']['image']['params'][$key], $old['commands']['image']['payload'][$key]);
        }
        $this->device->forceFill(['capabilities' => $old])->save();

        $migration = require database_path('migrations/2026_12_13_220000_add_image_fit_params_to_led_display_devices.php');
        $migration->up();
        $migration->up();
        $this->assertEquals(DeviceCapabilityCatalog::ledDisplay(), $this->device->fresh()->capabilities);

        LedDisplayServer::actingAs($this->user)->tool(InvokeDeviceCommandTool::class, [
            'device_id' => $this->device->id,
            'command' => 'image',
            'params' => ['image_url' => self::URL, 'fit' => 'cover', 'position' => 'default', 'background' => ''],
        ])->assertOk();
        $this->assertSame('cover', $this->published['fit']);
        $this->assertArrayNotHasKey('background', $this->published);

        $migration->down();
        $this->assertEquals($old, $this->device->fresh()->capabilities);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function sendImage(array $params): mixed
    {
        return LedDisplayServer::actingAs($this->user)->tool(DisplaySendImageTool::class, [
            'device_id' => $this->device->id,
            'image_url' => self::URL,
            ...$params,
        ]);
    }
}
