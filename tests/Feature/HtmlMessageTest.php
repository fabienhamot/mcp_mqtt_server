<?php

namespace Tests\Feature;

use App\Filament\Resources\DeviceResource\Pages\ListDevices;
use App\Models\Device;
use App\Models\User;
use App\Services\DisplayHtmlRenderer;
use App\Services\DisplayPayload;
use App\Services\MqttPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class HtmlMessageTest extends TestCase
{
    use RefreshDatabase;

    private Device $device;

    /** @var array<string, mixed>|null */
    private ?array $published = null;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $user = User::factory()->create();
        $user->forceFill(['is_admin' => true])->save();
        $this->actingAs($user);
        $this->device = Device::factory()->create(['type' => 'led_display']);

        $this->mock(MqttPublisher::class, function (MockInterface $mock): void {
            $mock->shouldReceive('publish')->andReturnUsing(function (string $topic, DisplayPayload $payload): void {
                $this->published = $payload->toArray();
            });
        });
    }

    public function test_one_page_is_sent_as_an_image(): void
    {
        $this->fakePages([255]);
        $this->send('<b>Bonjour</b>')->assertHasNoTableActionErrors();

        $this->assertSame('image', $this->published['type']);
        $this->assertArrayNotHasKey('images', $this->published);
        $this->assertArrayNotHasKey('duration', $this->published);
        $this->assertSame(255, $this->redOf($this->published['content']));
        Process::assertRan(fn ($process): bool => $process->input === '<b>Bonjour</b>' && is_array($process->command));
    }

    public function test_several_pages_loop_in_order(): void
    {
        $this->fakePages([10, 120, 250]);
        $this->send('long', ['priority' => 'high']);

        $this->assertSame([10, 120, 250], array_map($this->redOf(...), $this->published['images']));
        $this->assertSame([10, 'high'], [$this->published['duration'], $this->published['priority']]);

        $this->send('long', ['duration' => 4]);
        $this->assertSame(4, $this->published['duration']);
    }

    public function test_preview_shows_pages_without_sending(): void
    {
        $this->fakePages([10, 120]);

        Livewire::test(ListDevices::class)
            ->mountTableAction('sendHtml', $this->device)
            ->setTableActionData(['html' => '<p>Bonjour</p>'])
            ->callFormComponentAction('html', 'preview', formName: 'mountedTableActionForm')
            ->assertSee('alt="Page 2"', false)
            ->assertDontSee('alt="Page 3"', false)
            ->setTableActionData(['html' => '<p>Autre</p>'])
            ->assertDontSee('alt="Page 1"', false);

        $this->assertNull($this->published);
        $this->assertSame([], Storage::disk('local')->files('display-images'));
    }

    /**
     * @param  array{string, int}  $answer
     */
    #[DataProvider('failures')]
    public function test_refused_html_is_explained_and_not_sent(array $answer, string $message): void
    {
        Process::fake(['*' => Process::result($answer[0], exitCode: $answer[1])]);

        $this->send('<p>x</p>')->assertNotified('HTML refusé');
        $this->assertNull($this->published);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        app(DisplayHtmlRenderer::class)->render('<p>x</p>');
    }

    /**
     * @return array<string, array{array{string, int}, string}>
     */
    public static function failures(): array
    {
        return [
            'trop long' => [['{"error": "Le contenu est trop long : 30 pages, 20 maximum."}', 0], '30 pages'],
            'arrêté' => [['', 137], 'trop complexe'],
            'illisible' => [['pas du JSON', 0], 'trop complexe'],
            'pas installé' => [['', 127], 'pas installée'],
        ];
    }

    public function test_empty_or_huge_html_is_not_converted(): void
    {
        Process::fake();
        $this->send('')->assertHasTableActionErrors(['html']);
        $this->send(str_repeat('a', DisplayHtmlRenderer::MAX_BYTES + 1))->assertNotified('HTML refusé');
        Process::assertNothingRan();
    }

    public function test_real_conversion(): void
    {
        $this->needsWeasyPrint();
        $renderer = app(DisplayHtmlRenderer::class);

        $pages = $renderer->render('<style>body{background:#ff0000}</style>')->pages;
        $this->assertCount(1, $pages);
        $this->assertSame([448, 128], array_slice(getimagesizefromstring($pages[0]), 0, 2));
        foreach ([[0, 0], [447, 127]] as [$x, $y]) {
            $this->assertSame(0xFF0000, imagecolorat(imagecreatefromstring($pages[0]), $x, $y));
        }

        // Centré en hauteur : le bloc de 28 pixels occupe les lignes 50 à 77
        $image = imagecreatefromstring($renderer->render('<div style="background:#00ff00;height:28px"></div>')->pages[0]);
        $green = array_filter(range(0, 127), fn (int $y): bool => imagecolorat($image, 200, $y) === 0x00FF00);
        $this->assertSame(range(50, 77), array_values($green));

        $this->assertCount(3, $renderer->render(str_repeat('<p style="break-after:page">a</p>', 2).'<p>b</p>')->pages);
    }

    public function test_real_macros_become_zones(): void
    {
        $this->needsWeasyPrint();
        $rendering = app(DisplayHtmlRenderer::class)->render(
            '<p style="break-after:page">Rien</p><div style="text-align:center; color:#ff0000; font: 40px monospace">{time:%H:%M}</div>'
            .'<p>{{time}} <span title="{date}">{inconnue}</span></p>'
        );

        $this->assertCount(2, $rendering->pages);
        $this->assertCount(2, $rendering->previews);
        $this->assertSame([[
            'text' => '{time:%H:%M}', 'size' => 40, 'color' => [255, 0, 0], 'font' => 'mono', 'align' => 'center', 'page' => 1,
        ]], array_map(fn (array $zone): array => array_diff_key($zone, array_flip(['x', 'baseline', 'width'])), $rendering->zones));
        ['x' => $x, 'width' => $width] = $rendering->zones[0];
        $this->assertEqualsWithDelta(224, $x + $width / 2, 2);

        // L'heure est dans l'aperçu, pas dans l'image envoyée
        $red = function (string $png): int {
            $image = imagecreatefromstring($png);
            $count = 0;
            foreach (range(0, 447) as $x) {
                foreach (range(0, 127) as $y) {
                    $count += imagecolorat($image, $x, $y) === 0xFF0000 ? 1 : 0;
                }
            }

            return $count;
        };
        $this->assertGreaterThan(200, $red($rendering->previews[1]));
        $this->assertSame(0, $red($rendering->pages[1]));
    }

    public function test_zones_are_sent_with_their_pages(): void
    {
        $zone = ['text' => '{time}', 'x' => 10, 'baseline' => 60, 'width' => 80, 'size' => 24, 'color' => [255, 255, 255], 'font' => 'sans-bold', 'align' => 'left', 'page' => 1];
        $this->fakePages([10, 120], ['zones' => [[...$zone, 'extra' => 'ignorée']], 'previews' => [$this->png(1), $this->png(2)]]);

        $this->send('<p>{time}</p>');
        $this->assertSame([$zone], $this->published['zones']);
        $this->assertCount(2, $this->published['images']);

        $this->fakePages([10]);
        $this->send('<p>Sans macro</p>');
        $this->assertArrayNotHasKey('zones', $this->published);
    }

    public function test_preview_with_macros_shows_example_pages(): void
    {
        $this->fakePages([10], ['zones' => [['text' => '{time}']], 'previews' => [$this->png(200)]]);

        Livewire::test(ListDevices::class)
            ->mountTableAction('sendHtml', $this->device)
            ->setTableActionData(['html' => '<p>{time}</p>'])
            ->callFormComponentAction('html', 'preview', formName: 'mountedTableActionForm')
            ->assertSee('Heure d\'exemple', false)
            ->assertSee($this->png(200), false)
            ->assertDontSee($this->png(10), false);
    }

    public function test_html_cannot_load_files_or_addresses(): void
    {
        $this->needsWeasyPrint();
        $path = tempnam(sys_get_temp_dir(), 'html').'.png';
        $red = imagecreatetruecolor(448, 128);
        imagefill($red, 0, 0, 0xFF0000);
        imagepng($red, $path);
        $image = fn (string $source): string => "<img src=\"{$source}\" style=\"display:block;width:400px;height:100px\">";

        try {
            $seen = fn (string $html): bool => imagecolorat(
                imagecreatefromstring(app(DisplayHtmlRenderer::class)->render($html)->pages[0]), 200, 64,
            ) === 0xFF0000;

            $this->assertTrue($seen($image('data:image/png;base64,'.base64_encode(file_get_contents($path)))));
            $this->assertFalse($seen($image("file://{$path}")));
            $this->assertFalse($seen($image($path)));
            $this->assertFalse($seen("<style>body{background:url(file://{$path})}</style>"));
        } finally {
            unlink($path);
        }
    }

    /**
     * @param  list<int>  $reds  quantité de rouge de chaque page
     * @param  array<string, mixed>  $extra  autres clés de la réponse (zones, previews)
     */
    private function fakePages(array $reds, array $extra = []): void
    {
        $pages = array_map($this->png(...), $reds);

        Process::fake(['*' => Process::result(json_encode(['pages' => $pages, ...$extra]))]);
    }

    /**
     * Page unie, en base64 comme dans la réponse du convertisseur
     */
    private function png(int $red): string
    {
        $image = imagecreatetruecolor(448, 128);
        imagefill($image, 0, 0, $red << 16);
        ob_start();
        imagepng($image);

        return base64_encode((string) ob_get_clean());
    }

    private function redOf(string $url): int
    {
        return imagecolorat(imagecreatefromstring($this->get($url)->assertOk()->getContent()), 5, 5) >> 16 & 0xFF;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function send(string $html, array $data = []): mixed
    {
        return Livewire::test(ListDevices::class)->callTableAction('sendHtml', $this->device, ['html' => $html, ...$data]);
    }

    private function needsWeasyPrint(): void
    {
        if (! is_file('/opt/weasyprint/bin/python')) {
            $this->markTestSkipped('WeasyPrint absent (présent dans l\'image Docker).');
        }
    }
}
