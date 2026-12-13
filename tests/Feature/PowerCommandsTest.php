<?php

namespace Tests\Feature;

use App\Mcp\Servers\LedDisplayServer;
use App\Mcp\Tools\InvokeDeviceCommandTool;
use App\Models\Device;
use App\Models\User;
use App\Services\DevicePermissionService;
use App\Services\MqttPublisher;
use App\Support\DeviceCapabilityCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PowerCommandsTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['shutdown'])]
    #[TestWith(['reboot'])]
    public function test_command_is_published_without_retain(string $command): void
    {
        $device = Device::factory()->create(['type' => 'led_display']);
        $this->mock(MqttPublisher::class)
            ->shouldReceive('publishRaw')->once()
            ->with($device->mqtt_topic, '{"type":"'.$command.'"}', false);

        $this->invoke($this->userWith($device, [$command]), $device, $command)->assertOk();
    }

    public function test_text_permission_does_not_allow_shutdown(): void
    {
        $device = Device::factory()->create(['type' => 'led_display']);
        $this->mock(MqttPublisher::class)->shouldNotReceive('publishRaw');

        $this->invoke($this->userWith($device, ['text', 'clear']), $device, 'shutdown')->assertHasErrors();
    }

    public function test_migration_adds_commands_without_changing_permissions(): void
    {
        $old = DeviceCapabilityCatalog::ledDisplay();
        unset($old['commands']['shutdown'], $old['commands']['reboot']);
        $device = Device::factory()->create(['type' => 'led_display', 'capabilities' => $old]);
        $relay = Device::factory()->create(['type' => 'relay', 'capabilities' => $old]);
        $user = $this->userWith($device, ['text']);

        $migration = require database_path('migrations/2026_12_13_200000_add_power_commands_to_led_display_devices.php');
        $migration->up();
        $migration->up();

        $this->assertEquals(DeviceCapabilityCatalog::ledDisplay(), $device->fresh()->capabilities);
        $this->assertEquals($old, $relay->fresh()->capabilities);
        $this->assertSame(['text'], $user->devices()->first()->pivot->allowed_actions);

        $migration->down();
        $this->assertEquals($old, $device->fresh()->capabilities);
    }

    /**
     * @param  list<string>  $actions
     */
    private function userWith(Device $device, array $actions): User
    {
        $user = User::factory()->create();
        app(DevicePermissionService::class)->grant($user, $device, $actions);

        return $user;
    }

    private function invoke(User $user, Device $device, string $command): mixed
    {
        return LedDisplayServer::actingAs($user)->tool(InvokeDeviceCommandTool::class, [
            'device_id' => $device->id,
            'command' => $command,
        ]);
    }
}
