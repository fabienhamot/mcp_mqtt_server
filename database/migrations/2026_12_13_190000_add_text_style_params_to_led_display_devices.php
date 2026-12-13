<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Les écrans existants gardent une copie de leurs capabilities : on y ajoute
 * font_size / font / color sur la commande « text », sans toucher au reste.
 */
return new class extends Migration
{
    private const PARAMS = [
        'font_size' => ['type' => 'integer', 'required' => false, 'min' => 8, 'max' => 128],
        'font' => [
            'type' => 'string',
            'required' => false,
            'enum' => ['default', 'sans', 'sans-bold', 'serif', 'serif-bold', 'mono', 'mono-bold'],
            'default' => 'default',
        ],
        'color' => ['type' => 'string', 'required' => false, 'max' => 32, 'format' => 'color'],
    ];

    private const PAYLOAD = ['font_size' => '{{font_size?}}', 'font' => '{{font?}}', 'color' => '{{color?}}'];

    public function up(): void
    {
        $this->eachTextCommand(function (array $text): array {
            $text['params'] = ($text['params'] ?? []) + self::PARAMS;
            $text['payload'] += self::PAYLOAD;

            return $text;
        });
    }

    public function down(): void
    {
        $this->eachTextCommand(function (array $text): array {
            $text['params'] = array_diff_key($text['params'] ?? [], self::PARAMS);
            $text['payload'] = array_diff_key($text['payload'], self::PAYLOAD);

            return $text;
        });
    }

    private function eachTextCommand(callable $change): void
    {
        $devices = DB::table('devices')
            ->where('type', 'led_display')
            ->whereNotNull('capabilities')
            ->get(['id', 'capabilities']);

        foreach ($devices as $device) {
            $capabilities = json_decode($device->capabilities, true);
            $text = $capabilities['commands']['text'] ?? null;

            if (! is_array($text) || ! is_array($text['payload'] ?? null)) {
                continue;
            }

            $capabilities['commands']['text'] = $change($text);

            DB::table('devices')->where('id', $device->id)->update([
                'capabilities' => json_encode($capabilities, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        }
    }
};
