<?php

namespace Tests\Feature;

use App\Filament\Resources\DeviceResource\Pages\ListDevices;
use App\Filament\Resources\LibraryFontResource\Pages\ManageLibraryFonts;
use App\Mcp\Servers\LedDisplayServer;
use App\Mcp\Tools\DisplaySendTextTool;
use App\Models\Device;
use App\Models\LibraryFont;
use App\Models\User;
use App\Services\DisplayHtmlRenderer;
use App\Services\DisplayPayload;
use App\Services\FontLibrary;
use App\Services\MqttPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FontLibraryTest extends TestCase
{
    use RefreshDatabase;

    /** Début d'un fichier TrueType : suffit au contrôle du format */
    private const TTF = "\x00\x01\x00\x00\x00\x10police";

    private User $user;

    private Device $device;

    /** @var array<string, mixed>|null */
    private ?array $published = null;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->user = User::factory()->create();
        $this->user->forceFill(['is_admin' => true])->save();
        $this->actingAs($this->user);
        $this->device = Device::factory()->create(['type' => 'led_display']);

        $this->mock(MqttPublisher::class, function (MockInterface $mock): void {
            $mock->shouldReceive('publish')->andReturnUsing(function (string $topic, DisplayPayload $payload): void {
                $this->published = $payload->toArray();
            });
        });
    }

    public function test_admin_adds_a_font_that_the_pi_can_download(): void
    {
        $this->addFont('Horloge LED', self::TTF)->assertHasNoActionErrors()->assertNotNotified('Police refusée');

        $font = LibraryFont::query()->sole();
        $this->assertSame(['Horloge LED', hash('sha256', self::TTF).'.ttf', strlen(self::TTF)], [$font->name, $font->file, $font->size]);

        // Sans session : le Pi n'a pas de compte
        auth()->logout();
        $this->get($font->url())
            ->assertOk()
            ->assertHeader('Content-Type', 'font/ttf')
            ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
        $this->assertSame(self::TTF, $this->get($font->url())->getContent());
    }

    /**
     * @param  array{string, string}  $font
     */
    #[DataProvider('refused')]
    public function test_bad_fonts_are_refused(array $font, string $message): void
    {
        app(FontLibrary::class)->add('Horloge', self::TTF);

        $this->expectExceptionMessage($message);
        app(FontLibrary::class)->add(...$font);
    }

    /**
     * @return array<string, array{array{string, string}, string}>
     */
    public static function refused(): array
    {
        return [
            'même nom' => [['horloge', 'OTTOautre'], 'déjà ce nom'],
            'même fichier' => [['Autre', self::TTF], 'déjà dans la bibliothèque'],
            'pas une police' => [['Autre', '<svg/>'], 'TTF ou OTF'],
            'nom avec guillemet' => [['Mon"nom', 'OTTO'], 'Nom invalide'],
            'nom vide' => [[' ', 'OTTO'], 'Nom invalide'],
            'trop lourde' => [['Autre', 'OTTO'.str_repeat('a', FontLibrary::MAX_BYTES)], '5 Mo'],
        ];
    }

    public function test_refused_upload_is_explained(): void
    {
        $this->addFont('Autre', 'pas une police')->assertNotified('Police refusée');
        $this->assertSame(0, LibraryFont::query()->count());
    }

    public function test_deleting_a_font_removes_its_file(): void
    {
        $font = app(FontLibrary::class)->add('Horloge', 'OTTO police');
        $this->assertTrue(Storage::disk('local')->exists("display-fonts/{$font->file}"));

        Livewire::test(ManageLibraryFonts::class)->callTableAction('delete', $font);

        Storage::disk('local')->assertMissing("display-fonts/{$font->file}");
        $this->get('/display-fonts/'.$font->file)->assertNotFound();
        $this->get('/display-fonts/..%2F..%2F.env.ttf')->assertNotFound();
    }

    public function test_text_can_use_a_library_font(): void
    {
        $font = app(FontLibrary::class)->add('Horloge', self::TTF);

        Livewire::test(ListDevices::class)
            ->callTableAction('sendText', $this->device, ['text' => '{time}', 'font' => "library:{$font->id}"])
            ->assertHasNoTableActionErrors();
        $this->assertSame(['Horloge', $font->url()], [$this->published['font'], $this->published['font_url']]);

        Livewire::test(ListDevices::class)->callTableAction('sendText', $this->device, ['text' => 'a', 'font' => 'mono']);
        $this->assertSame('mono', $this->published['font']);
        $this->assertArrayNotHasKey('font_url', $this->published);
    }

    public function test_mcp_text_accepts_a_library_font_by_name(): void
    {
        $font = app(FontLibrary::class)->add('Horloge LED', self::TTF);
        $send = fn (string $name) => LedDisplayServer::actingAs($this->user)->tool(DisplaySendTextTool::class, [
            'device_id' => $this->device->id, 'text' => 'Bonjour', 'font' => $name,
        ]);

        $send('horloge led')->assertOk();
        $this->assertSame(['Horloge LED', $font->url()], [$this->published['font'], $this->published['font_url']]);

        $this->published = null;
        $send('Inconnue')->assertHasErrors();
        $this->assertNull($this->published);
    }

    public function test_real_html_uses_the_font_and_its_zones_name_it(): void
    {
        $file = collect(['/usr/share/fonts/truetype/dejavu/DejaVuSerif.ttf', '/System/Library/Fonts/Supplemental/Courier New.ttf'])->first(fn (string $path): bool => is_file($path));

        if (! is_file('/opt/weasyprint/bin/python') || $file === null) {
            $this->markTestSkipped('WeasyPrint ou police d\'essai absente (présents dans l\'image Docker).');
        }

        $font = app(FontLibrary::class)->add('Ma Serif', (string) file_get_contents($file));
        $html = '<p style="font-family: \'Ma Serif\'; font-size: 40px">Il est {time}</p>';
        $rendering = app(DisplayHtmlRenderer::class)->render($html);

        $this->assertSame(['Ma Serif', $font->url()], [$rendering->zones[0]['font'], $rendering->zones[0]['font_url']]);
        // La police change le dessin du texte fixe
        $default = app(DisplayHtmlRenderer::class)->render('<p style="font-size: 40px">Il est {time}</p>');
        $this->assertNotSame($default->pages[0], $rendering->pages[0]);
        $this->assertArrayNotHasKey('font_url', $default->zones[0]);
    }

    private function addFont(string $name, string $bytes): mixed
    {
        return Livewire::test(ManageLibraryFonts::class)->callAction('create', [
            'name' => $name,
            'upload' => UploadedFile::fake()->createWithContent('police.ttf', $bytes),
        ]);
    }
}
