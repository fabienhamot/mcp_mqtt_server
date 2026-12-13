<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Les écrans existants gardent une copie de leurs capabilities : on y ajoute
 * fit / position / background sur la commande « image », sans toucher au reste.
 */
return new class extends Migration
{
    private const PARAMS = [
        'fit' => [
            'type' => 'string',
            'required' => false,
            'enum' => ['default', 'contain', 'cover', 'stretch', 'none'],
            'default' => 'default',
        ],
        'position' => [
            'type' => 'string',
            'required' => false,
            'enum' => ['default', 'center', 'top', 'bottom', 'left', 'right'],
            'default' => 'default',
        ],
        'background' => ['type' => 'string', 'required' => false, 'max' => 32, 'format' => 'color'],
    ];

    private const PAYLOAD = ['fit' => '{{fit?}}', 'position' => '{{position?}}', 'background' => '{{background?}}'];

    public function up(): void
    {
        $this->eachImageCommand(function (array $image): array {
            $image['params'] = ($image['params'] ?? []) + self::PARAMS;
            $image['payload'] += self::PAYLOAD;

            return $image;
        });
    }

    public function down(): void
    {
        $this->eachImageCommand(function (array $image): array {
            $image['params'] = array_diff_key($image['params'] ?? [], self::PARAMS);
            $image['payload'] = array_diff_key($image['payload'], self::PAYLOAD);

            return $image;
        });
    }

    private function eachImageCommand(callable $change): void
    {
        $devices = DB::table('devices')
            ->where('type', 'led_display')
            ->whereNotNull('capabilities')
            ->get(['id', 'capabilities']);

        foreach ($devices as $device) {
            $capabilities = json_decode($device->capabilities, true);
            $image = $capabilities['commands']['image'] ?? null;

            if (! is_array($image) || ! is_array($image['payload'] ?? null)) {
                continue;
            }

            $capabilities['commands']['image'] = $change($image);

            DB::table('devices')->where('id', $device->id)->update([
                'capabilities' => json_encode($capabilities, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        }
    }
};
