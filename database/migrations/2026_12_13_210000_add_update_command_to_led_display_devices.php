<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ajoute update aux écrans existants, qui gardent une copie de leurs
 * capabilities. Les permissions des utilisateurs ne changent pas.
 */
return new class extends Migration
{
    private const COMMANDS = [
        'update' => [
            'description' => 'Mettre à jour le logiciel de l\'écran',
            'params' => [],
            'payload' => ['type' => 'update'],
        ],
    ];

    public function up(): void
    {
        $this->eachDisplay(fn (array $commands): array => $commands + self::COMMANDS);
    }

    public function down(): void
    {
        $this->eachDisplay(fn (array $commands): array => array_diff_key($commands, self::COMMANDS));
    }

    private function eachDisplay(callable $change): void
    {
        $devices = DB::table('devices')
            ->where('type', 'led_display')
            ->whereNotNull('capabilities')
            ->get(['id', 'capabilities']);

        foreach ($devices as $device) {
            $capabilities = json_decode($device->capabilities, true);

            if (! is_array($capabilities['commands'] ?? null)) {
                continue;
            }

            $capabilities['commands'] = $change($capabilities['commands']);

            DB::table('devices')->where('id', $device->id)->update([
                'capabilities' => json_encode($capabilities, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        }
    }
};
