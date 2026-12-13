<?php

namespace Tests\Feature;

use App\Enums\ImageFit;
use App\Filament\Resources\DeviceResource\Pages\ListDevices;
use App\Mcp\Servers\LedDisplayServer;
use App\Mcp\Tools\DisplaySendImageTool;
use App\Models\Device;
use App\Models\User;
use App\Services\DisplayImageConverter;
use App\Services\DisplayPayload;
use App\Services\MqttPublisher;
use GdImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class ImageUploadTest extends TestCase
{
    use RefreshDatabase;

    private const SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 448 128"><rect width="224" height="128" fill="#f00"/></svg>';

    private User $user;

    private Device $device;

    /** @var array<string, mixed>|null */
    private ?array $published = null;

    private int $messages = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->user = User::factory()->create();
        $this->user->forceFill(['is_admin' => true])->save();
        $this->device = Device::factory()->create(['type' => 'led_display']);

        $this->mock(MqttPublisher::class, function (MockInterface $mock): void {
            $mock->shouldReceive('publish')->andReturnUsing(function (string $topic, DisplayPayload $payload): void {
                $this->published = $payload->toArray();
                $this->messages++;
            });
        });
    }

    public function test_uploaded_file_is_hosted_for_the_display(): void
    {
        $this->upload($this->image(2048, 1024, 'jpeg'), 'photo.jpg', ['fit' => 'cover'])
            ->assertHasNoTableActionErrors();

        $this->assertSame('cover', $this->published['fit']);
        $this->assertMatchesRegularExpression('#/display-images/[A-Za-z0-9]{40}\.png$#', $this->published['content']);

        // Le Pi n'a ni compte ni session
        auth()->logout();
        $response = $this->get($this->published['content'])->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertFalse($response->headers->has('Set-Cookie'));
        $this->assertSame([1024, 512], array_slice(getimagesizefromstring($response->getContent()), 0, 2));
    }

    #[DataProvider('animations')]
    public function test_animation_is_hosted_unchanged(string $extension, string $base64): void
    {
        $bytes = base64_decode($base64);
        $this->upload($bytes, "anim.{$extension}")->assertHasNoTableActionErrors();

        $this->assertStringEndsWith(".{$extension}", $this->published['content']);
        $response = $this->get($this->published['content'])->assertHeader('Content-Type', "image/{$extension}");
        $this->assertSame($bytes, $response->getContent());
    }

    /**
     * Animations rouge / vert de 8 × 8 pixels, créées avec Pillow.
     *
     * @return array<string, array{string, string}>
     */
    public static function animations(): array
    {
        return [
            'gif' => ['gif', 'R0lGODlhCAAIAIEAAP8AAAAAAAAAAAAAACH/C05FVFNDQVBFMi4wAwEAAAAh+QQACgAAACwAAAAACAAIAAAIDwABCBxIsKDBgwgTKkwYEAAh+QQBCgABACwAAAAACAAIAIEA/wAAAAAAAAAAAAAIDwABCBxIsKDBgwgTKkwYEAA7'],
            'webp' => ['webp', 'UklGRoQAAABXRUJQVlA4WAoAAAACAAAABwAABwAAQU5JTQYAAAAAAAAAAABBTk1GKAAAAAAAAAAAAAcAAAcAAGQAAAJWUDhMDwAAAC8HwAEABxD9j/4HIqL/AQBBTk1GKAAAAAAAAAAAAAcAAAcAAGQAAABWUDhMDwAAAC8HwAEAB9D/iP4HIqL/AQA='],
        ];
    }

    public function test_heavy_animation_is_refused(): void
    {
        $gif = base64_decode(self::animations()['gif'][1]);

        $this->upload($gif.str_repeat("\0", 5 * 1024 * 1024), 'anim.gif')->assertNotified('Image refusée');
        $this->assertNull($this->published);
    }

    public function test_refused_file_is_not_sent(): void
    {
        $this->upload('pas une image', 'photo.png')->assertNotified('Image refusée');

        $this->assertNull($this->published);
        $this->assertSame([], Storage::disk('local')->files('display-images'));
    }

    public function test_form_requires_a_file_or_an_address(): void
    {
        $this->actingAs($this->user);

        Livewire::test(ListDevices::class)
            ->callTableAction('sendImage', $this->device, ['fit' => 'cover'])
            ->assertHasTableActionErrors(['image_url']);
        $this->assertNull($this->published);
    }

    public function test_several_images_are_sent_as_one_loop_in_order(): void
    {
        $this->uploadSeveral([10, 20, 30], ['fit' => 'cover', 'duration' => 5, 'priority' => 'high'])
            ->assertHasNoTableActionErrors();

        $this->assertSame(1, $this->messages);
        $widths = array_map(
            fn (string $url): int => getimagesizefromstring($this->get($url)->getContent())[0],
            $this->published['images'],
        );
        $this->assertSame([10, 20, 30], $widths);
        $this->assertSame($this->published['images'][0], $this->published['content']);
        $this->assertSame([5, 'cover', 'high'], [$this->published['duration'], $this->published['fit'], $this->published['priority']]);
    }

    public function test_loop_gets_a_default_duration_but_not_a_single_image(): void
    {
        $this->uploadSeveral([10, 20], ['duration' => 0]);
        $this->assertSame(10, $this->published['duration']);

        $this->upload($this->image(10, 10), 'a.png');
        $this->assertArrayNotHasKey('duration', $this->published);
        $this->assertArrayNotHasKey('images', $this->published);
    }

    public function test_loop_with_a_refused_file_sends_nothing(): void
    {
        $this->upload('', '', [
            'files' => [
                UploadedFile::fake()->createWithContent('a.png', $this->image(10, 10)),
                UploadedFile::fake()->createWithContent('b.png', 'pas une image'),
            ],
        ])->assertNotified('Image refusée');

        $this->assertSame(0, $this->messages);
    }

    public function test_form_limits(): void
    {
        $this->uploadSeveral([10], ['duration' => 3601])->assertHasTableActionErrors(['duration']);
        $this->uploadSeveral(array_fill(0, 21, 10))->assertHasTableActionErrors(['files']);
        $this->assertSame(0, $this->messages);
    }

    public function test_mcp_sends_a_loop(): void
    {
        $urls = ['https://example.com/1.png', 'https://example.com/2.gif'];
        $this->sendImage(['image_urls' => $urls, 'fit' => 'cover'])->assertOk();

        $this->assertSame(
            ['type' => 'image', 'content' => $urls[0], 'priority' => 'normal', 'duration' => 10, 'fit' => 'cover', 'images' => $urls],
            $this->published,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     */
    #[DataProvider('invalidLoops')]
    public function test_mcp_refuses_invalid_loops(array $params): void
    {
        $this->sendImage($params)->assertHasErrors();
        $this->assertSame(0, $this->messages);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidLoops(): array
    {
        $url = 'https://example.com/1.png';

        return [
            'une seule' => [['image_urls' => [$url]]],
            'trop' => [['image_urls' => array_fill(0, 21, $url)]],
            'autre protocole' => [['image_urls' => [$url, 'ftp://example.com/2.png']]],
            'avec image_url' => [['image_urls' => [$url, $url], 'image_url' => $url]],
            'avec svg' => [['image_urls' => [$url, $url], 'svg' => self::SVG]],
        ];
    }

    public function test_image_expires_then_is_deleted_by_the_next_upload(): void
    {
        $this->upload($this->image(10, 10), 'a.png');
        $old = $this->published['content'];

        $path = Storage::disk('local')->files('display-images')[0];
        $this->get($old)->assertOk();

        touch(Storage::disk('local')->path($path), now()->subHours(25)->getTimestamp());
        clearstatcache();
        $this->get($old)->assertNotFound();

        $this->upload($this->image(10, 10), 'b.png');
        Storage::disk('local')->assertMissing($path);
    }

    public function test_unknown_image_is_not_found(): void
    {
        $this->get('/display-images/'.str_repeat('a', 40).'.png')->assertNotFound();
        $this->get('/display-images/..%2F..%2F.env.png')->assertNotFound();
    }

    public function test_mcp_sends_svg(): void
    {
        $png = $this->image(1024, 293);
        Process::fake(['*' => Process::result($png)]);

        $this->sendImage(['svg' => self::SVG, 'background' => '#003080'])->assertOk();

        // Le faux processus ajoute un saut de ligne à la sortie
        $this->assertSame($png, rtrim($this->get($this->published['content'])->getContent(), "\n"));
        Process::assertRan(fn ($process): bool => $process->input === self::SVG && is_array($process->command));
    }

    public function test_mcp_needs_exactly_one_source(): void
    {
        Process::fake();

        $this->sendImage([])->assertHasErrors();
        $this->sendImage(['svg' => self::SVG, 'image_url' => 'https://example.com/a.png'])->assertHasErrors();
        $this->assertNull($this->published);
        Process::assertNothingRan();
    }

    public function test_svg_is_not_converted_without_permission(): void
    {
        Process::fake();
        $this->user->forceFill(['is_admin' => false])->save();

        $this->sendImage(['svg' => self::SVG])->assertHasErrors();
        Process::assertNothingRan();
    }

    public function test_missing_svg_tool_is_explained(): void
    {
        Process::fake(['*' => Process::result(exitCode: 127)]);

        $this->expectExceptionMessage('pas installée');
        $this->converter()->toPng(self::SVG);
    }

    #[DataProvider('formats')]
    public function test_every_format_keeps_colors(string $format): void
    {
        $png = imagecreatefromstring($this->converter()->toPng($this->image(60, 40, $format)));

        $this->assertSame([60, 40], [imagesx($png), imagesy($png)]);
        $this->assertColor([255, 0, 0], $png, 30, 20);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function formats(): array
    {
        return ['png' => ['png'], 'jpeg' => ['jpeg'], 'gif' => ['gif'], 'webp' => ['webp']];
    }

    public function test_transparency_is_kept(): void
    {
        $source = imagecreatetruecolor(2000, 100);
        imagealphablending($source, false);
        imagesavealpha($source, true);
        imagefill($source, 0, 0, imagecolorallocatealpha($source, 0, 0, 0, 127));
        ob_start();
        imagepng($source);

        $png = imagecreatefromstring($this->converter()->toPng(ob_get_clean()));
        $this->assertSame(127, imagecolorsforindex($png, imagecolorat($png, 5, 5))['alpha']);
    }

    /**
     * Orientation EXIF => coin où doit se retrouver le coin rouge (en haut à gauche du fichier).
     */
    #[DataProvider('orientations')]
    public function test_phone_photo_is_upright_and_loses_its_metadata(int $orientation, int $x, int $y, int $width): void
    {
        $source = imagecreatetruecolor(80, 40);
        imagefilledrectangle($source, 0, 0, 20, 10, imagecolorallocate($source, 255, 0, 0));
        ob_start();
        imagejpeg($source, null, 100);
        $tiff = "MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00".chr($orientation)."\x00\x00\x00\x00\x00\x00";
        $exif = "Exif\x00\x00".$tiff;
        $jpeg = "\xFF\xD8\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr(ob_get_clean(), 2);

        $bytes = $this->converter()->toPng($jpeg);
        $png = imagecreatefromstring($bytes);

        $this->assertSame($width, imagesx($png));
        $this->assertColor([255, 0, 0], $png, $x < 0 ? imagesx($png) - 4 : 4, $y < 0 ? imagesy($png) - 4 : 4);
        $this->assertStringNotContainsString('Exif', $bytes);
    }

    /**
     * @return array<int, array{int, int, int, int}>
     */
    public static function orientations(): array
    {
        return [
            1 => [1, 1, 1, 80], 2 => [2, -1, 1, 80], 3 => [3, -1, -1, 80], 4 => [4, 1, -1, 80],
            5 => [5, 1, 1, 40], 6 => [6, -1, 1, 40], 7 => [7, -1, -1, 40], 8 => [8, 1, -1, 40],
        ];
    }

    #[DataProvider('refused')]
    public function test_bad_files_are_refused(string $bytes): void
    {
        $this->expectException(RuntimeException::class);
        $this->converter()->toPng($bytes);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refused(): array
    {
        return [
            'vide' => [''],
            'html' => ['<html><body>bonjour</body></html>'],
            'bmp' => ["BM\x3a\x00\x00\x00\x00\x00\x00\x00\x36\x00\x00\x00\x28\x00\x00\x00\x01\x00\x00\x00\x01\x00\x00\x00\x01\x00\x18\x00".str_repeat("\x00", 28)],
            'png géant' => ["\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR\x00\x00\xff\xff\x00\x00\xff\xff\x08\x06\x00\x00\x00\x00\x00\x00\x00"],
            'png tronqué' => ["\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR\x00\x00\x00\x10\x00\x00\x00\x10\x08\x06\x00\x00\x00\x00\x00\x00\x00"],
            'svg avec entités' => ['<!DOCTYPE svg [<!ENTITY a "b">]><svg xmlns="http://www.w3.org/2000/svg"/>'],
            'svg trop lourd' => ['<svg>'.str_repeat(' ', DisplayImageConverter::MAX_SVG_BYTES).'</svg>'],
            'svg invalide' => ['<svg xmlns="http://www.w3.org/2000/svg"><g></svg>'],
        ];
    }

    public function test_real_svg_conversion(): void
    {
        $this->needsRsvg();
        $svg = "<?xml version=\"1.0\"?>\n<!-- logo -->\n".self::SVG;

        $png = imagecreatefromstring($this->converter()->toPng($svg));
        $this->assertSame(1024, imagesx($png));
        $this->assertColor([255, 0, 0], $png, 100, 100);
        $this->assertSame(127, imagecolorsforindex($png, imagecolorat($png, 900, 100))['alpha']);

        $fitted = imagecreatefromstring($this->converter()->toPng($svg, ImageFit::None));
        $this->assertSame([448, 128], [imagesx($fitted), imagesy($fitted)]);
    }

    public function test_svg_cannot_read_server_files(): void
    {
        $this->needsRsvg();
        $path = tempnam(sys_get_temp_dir(), 'svg').'.png';
        file_put_contents($path, $this->image(50, 50));

        try {
            foreach (["file://{$path}", $path, '../../../../../..'.$path] as $href) {
                $png = imagecreatefromstring($this->converter()->toPng(
                    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 50 50">'
                    ."<image href=\"{$href}\" width=\"50\" height=\"50\"/></svg>"
                ));
                $this->assertSame(127, imagecolorsforindex($png, imagecolorat($png, 500, 500))['alpha'], $href);
            }
        } finally {
            unlink($path);
        }
    }

    private function needsRsvg(): void
    {
        if ((new ExecutableFinder)->find('rsvg-convert') === null) {
            $this->markTestSkipped('rsvg-convert absent (présent dans l\'image Docker).');
        }
    }

    private function converter(): DisplayImageConverter
    {
        return app(DisplayImageConverter::class);
    }

    private function image(int $width, int $height, string $format = 'png'): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 0, 0));
        ob_start();
        ('image'.$format)($image);

        return (string) ob_get_clean();
    }

    /**
     * @param  array{int, int, int}  $expected
     */
    private function assertColor(array $expected, GdImage $image, int $x, int $y): void
    {
        $color = imagecolorsforindex($image, imagecolorat($image, $x, $y));

        $this->assertEqualsWithDelta($expected, [$color['red'], $color['green'], $color['blue']], 12);
        $this->assertSame(0, $color['alpha']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function upload(string $bytes, string $name, array $data = []): mixed
    {
        $this->actingAs($this->user);

        return Livewire::test(ListDevices::class)->callTableAction('sendImage', $this->device, [
            'files' => [UploadedFile::fake()->createWithContent($name, $bytes)],
            ...$data,
        ]);
    }

    /**
     * @param  list<int>  $widths
     * @param  array<string, mixed>  $data
     */
    private function uploadSeveral(array $widths, array $data = []): mixed
    {
        return $this->upload('', '', [
            'files' => array_map(
                fn (int $width): UploadedFile => UploadedFile::fake()->createWithContent("{$width}.png", $this->image($width, 10)),
                $widths,
            ),
            ...$data,
        ]);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function sendImage(array $params): mixed
    {
        return LedDisplayServer::actingAs($this->user)->tool(DisplaySendImageTool::class, [
            'device_id' => $this->device->id,
            ...$params,
        ]);
    }
}
