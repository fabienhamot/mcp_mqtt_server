<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\DisplayClearTool;
use App\Mcp\Tools\DisplayGetStatusTool;
use App\Mcp\Tools\DisplaySendHtmlTool;
use App\Mcp\Tools\DisplaySendImageTool;
use App\Mcp\Tools\DisplaySendTextTool;
use App\Mcp\Tools\DisplaySetColorTool;
use App\Mcp\Tools\InvokeDeviceCommandTool;
use App\Mcp\Tools\ListDevicesTool;
use App\Mcp\Tools\ListFontsTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Tool;

#[Name('LED Display Server')]
#[Version('1.1.0')]
#[Instructions('Serveur domotique MQTT. Auth OAuth Passport requise. 1) ListDevices pour découvrir id, type et capabilities.commands. 2) InvokeDeviceCommand(device_id, command, params) pour toute commande déclarée. Les tools DisplaySendText/Image/Html/SetColor/Clear restent disponibles pour les écrans led_display ; DisplaySendHtml met en page du HTML (avec horloge à jour grâce aux macros) et renvoie son aperçu, ListFonts donne les polices utilisables. DisplayGetStatus lit le dernier statut connu. Les commandes shutdown et reboot agissent sur le Raspberry Pi d\'un écran : après shutdown, seule une coupure de courant permet de le rallumer ; demander confirmation avant de les envoyer. La commande update installe la dernière version du logiciel de l\'écran ; une à deux minutes après, DisplayGetStatus donne le résultat dans status.update et la version en cours dans status.version.')]
class LedDisplayServer extends Server
{
    /**
     * @var array<int, class-string<Tool>>
     */
    protected array $tools = [
        ListDevicesTool::class,
        InvokeDeviceCommandTool::class,
        DisplaySendTextTool::class,
        DisplaySendImageTool::class,
        DisplaySendHtmlTool::class,
        ListFontsTool::class,
        DisplaySetColorTool::class,
        DisplayClearTool::class,
        DisplayGetStatusTool::class,
    ];

    /**
     * @var array<int, class-string<Server\Resource>>
     */
    protected array $resources = [];

    /**
     * @var array<int, class-string<Prompt>>
     */
    protected array $prompts = [];
}
