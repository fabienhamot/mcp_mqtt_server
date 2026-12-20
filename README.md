# LED Display Server

Serveur central Laravel d'une plateforme domotique pilotable par IA.

```
Agent IA (Claude) → [MCP/HTTP + OAuth Passport] → ce serveur → [MQTT] → Mosquitto → Raspberry Pi (écran LED)
```

Le serveur ne fait **aucun rendu**. Il authentifie, vérifie les permissions, publie des payloads MQTT stricts, et journalise.

## Stack

- Laravel 12 / PHP 8.3.38
- [`laravel/mcp`](https://laravel.com/docs/mcp) — tools MCP
- [`laravel/passport`](https://laravel.com/docs/passport) — OAuth 2.1 pour les agents
- [`php-mqtt/laravel-client`](https://github.com/php-mqtt/laravel-client) — publication MQTT
- PostgreSQL 16
- Docker Compose (app PHP-FPM + nginx + Postgres + Mosquitto) — **pas de Node en production**
- GitHub Actions → build/push `ghcr.io`
- Node.js (dev only, Vite/Tailwind) : **≥ 22.23.4** / **≥ 24.22.1** / **≥ 26.12.1** (CVE-2026-111497 Brotli) — voir `.nvmrc`

## Contrat MQTT (Raspberry Pi)

Topic : `display/led/#` (le `mqtt_topic` du device en base, ex. `display/led`)

Payload JSON **exact** :

```json
{
  "type": "text|image|color|clear",
  "content": "...",
  "duration": 10,
  "priority": "normal|high"
}
```

| type | content |
|------|---------|
| `text` | texte à afficher |
| `image` | URL `http(s)` uniquement (jamais de binaire) |
| `color` | hex `#RRGGBB` / `#RGB` ou `r,g,b` |
| `clear` | ignoré |

`duration` et `priority` sont optionnels (`priority` défaut `normal`).

`type=text` accepte aussi `font_size` (8 à 128) et `font` (`default`, `sans`, `sans-bold`, `serif`, `serif-bold`, `mono`, `mono-bold`) et `color` (`[r,g,b]`, `#RRGGBB`, `#RGB` ou `r,g,b`). Absents, ou `font` à `default`, l'écran applique les valeurs `text.font_size`, `text.font` et `text.color` de son `config.yaml`.

`type=image` accepte aussi `fit` (`default`, `contain`, `cover`, `stretch`, `none`), `position` (`default`, `center`, `top`, `bottom`, `left`, `right`) et `background` (mêmes formats que `color`). Sinon, l'écran applique la section `image` de son `config.yaml`. Formats : PNG, JPEG, GIF et WebP, animés ou non.

Le serveur peut aussi héberger l'image : fichier choisi dans l'administration (PNG, JPEG, GIF, WebP ou SVG, 12 Mo maximum) ou source SVG passée à `DisplaySendImage` (`svg`). Il la convertit en PNG de 1024 pixels au plus, sans métadonnées, et envoie son adresse au Pi. Les GIF et WebP animés sont transmis tels quels (5 Mo et 4 millions de pixels par image maximum). Cette adresse est publique mais impossible à deviner ; elle expire après 24 heures et le fichier est effacé à l'envoi suivant. Les adresses de fichiers SVG distants ne sont pas acceptées.

Dans l'administration, le bouton **Image** accepte jusqu'à 20 fichiers : l'écran les affiche en boucle, dans l'ordre choisi, pendant la durée indiquée (10 secondes chacun par défaut), jusqu'au prochain message. Le message contient alors `images`, la liste des adresses. `DisplaySendImage` fait de même avec `image_urls`. Un Pi pas encore à jour affiche seulement la première image.

Le bouton **HTML** convertit du HTML en images de 448 × 128 pixels, avec un aperçu avant l'envoi. Un contenu trop long est découpé en pages (20 au maximum), qui tournent en boucle pendant la durée indiquée ; `break-after: page` force un changement de page. La conversion (`docker/html/render.py`, WeasyPrint) ignore le JavaScript et ne charge ni fichier ni adresse : seules les images « data: » sont acceptées. Elle est installée dans l'image Docker seulement. Le Pi reçoit des images ordinaires.

Le texte HTML peut contenir les macros de l'écran (`{time}`, `{date}`, `{weekday}`, `{month}`, `{year}`, `{countdown:2026-12-25 18:00}`, avec un format comme `{time:%H:%M:%S}`). Elles ne sont pas dessinées dans les images : le message porte leurs **zones** (position, taille, couleur, police, alignement) et le Pi y écrit l'heure à jour, chaque seconde. L'aperçu montre une heure d'exemple, dans le fuseau `APP_TIMEZONE`. Une macro reste sur une ligne ; les polices de base sont celles du Pi (DejaVu), comme dans l'image Docker. `{{` affiche une accolade. Un Pi antérieur aux zones affiche les images sans les macros.

**Polices** (menu Domotique) : on y ajoute un fichier TTF ou OTF (5 Mo au plus) sous un nom, par exemple `Horloge`. Le HTML l'utilise avec `font-family: "Horloge"`, l'aperçu aussi, et le bouton **Texte** la propose (groupe « Bibliothèque »), comme l'outil MCP `DisplaySendText` par son nom. Le message donne au Pi l'adresse de la police (`/display-fonts/<empreinte>.ttf`, publique, sans compte) : il la télécharge une fois et la garde, et ses macros sont écrites dans la même police que la page. Un seul fichier par police : le gras ou l'italique ne sont pas imités. Les fichiers sont dans `storage/app/private/display-fonts` (volume `app_storage`). Supprimer une police supprime son fichier ; un message qui l'utilise encore prend la police par défaut. Vérifiez que la licence permet l'usage (licence OFL des polices Google Fonts, par exemple).

Les commandes `reboot` et `shutdown` (`{"type":"reboot"}`, `{"type":"shutdown"}`) agissent sur le Raspberry Pi. Le Pi les refuse tant que `allow_remote_power` n'est pas activé dans son `config.yaml`. Elles s'envoient avec `InvokeDeviceCommand` et demandent une permission dédiée.

La commande `update` (`{"type":"update"}`) installe sur le Pi la dernière version de `main` du dépôt `led_display_client`. Le Pi la refuse tant que `allow_remote_update` n'est pas activé. Il publie ensuite `version` et `update` (`result`, `message`, `at`) dans son état, visibles avec `DisplayGetStatus`.

## Tools MCP

Endpoint : `POST /mcp/led-display` (middleware `auth:api`)

| Tool | Rôle |
|------|------|
| `ListDevices` | devices accessibles à l'utilisateur |
| `DisplaySendText` | publie `type=text` (`font_size`, `font` et `color` optionnels ; `font` accepte aussi une police de la bibliothèque) |
| `DisplaySendImage` | publie `type=image` depuis une adresse (`image_url`) ou un SVG (`svg`) ; `fit`, `position` et `background` optionnels |
| `DisplaySendHtml` | convertit du HTML comme le bouton HTML (pages, macros mises à jour par l'écran, polices de la bibliothèque) et publie l'image ou la suite d'images ; `preview_only` renvoie l'aperçu sans rien envoyer. La réponse joint les images d'aperçu (4 au plus ; `preview: false` pour les omettre) |
| `ListFonts` | polices de l'écran et de la bibliothèque, à utiliser dans `font` ou `font-family` (l'ajout et la suppression restent dans l'administration) |
| `DisplaySetColor` | publie `type=color` |
| `DisplayClear` | publie `type=clear` |
| `DisplayGetStatus` | dernier `status` / `last_seen_at` connus |

La commande générique `text` (`InvokeDeviceCommand`) accepte aussi le nom d'une police de la bibliothèque dans `font`, même si les capabilities enregistrées sur l'écran n'en listent pas : le message reçoit alors `font_url`.

Chaque tool vérifie les permissions (`device_user_permissions.allowed_actions`), récupère `mqtt_topic`, publie, écrit un `display_logs`.

> **Note API laravel/mcp** : structure basée sur la doc officielle (`Server` + `$tools`, `Tool::handle(Request): Response`, `schema(JsonSchema)`, enregistrement dans `routes/ai.php` via `Mcp::web` + `Mcp::oauthRoutes`). Si un attribut / namespace change dans une version future du package, vérifier https://laravel.com/docs/mcp.

## Installation locale (Docker)

Prérequis VPS : réseau Docker partagé avec Caddy :

```bash
docker network create proxy   # une seule fois si absent
```

```bash
cp .env.example .env
# APP_URL=https://led.ton-domaine.fr

# Mot de passe Mosquitto
chmod +x docker/mosquitto/generate-passwd.sh
./docker/mosquitto/generate-passwd.sh ledserver changeme
# ou :
docker run --rm -v "$PWD/docker/mosquitto:/mosquitto/config" eclipse-mosquitto:2 \
  mosquitto_passwd -b -c /mosquitto/config/passwd ledserver changeme

# Aligner MQTT_AUTH_* dans .env
# MQTT_AUTH_USERNAME=ledserver
# MQTT_AUTH_PASSWORD=changeme

docker compose build
docker compose up -d

docker compose exec app php artisan key:generate --force
docker compose exec app php artisan migrate --force
docker compose exec app php artisan passport:keys --force
docker compose exec app php artisan db:seed --force
```

### Reverse-proxy Caddy

Le service `web` (`container_name: led-display-web`) n'expose plus de port public : Caddy termine le TLS et reverse-proxifie sur le réseau `proxy`.

1. Ajoute le snippet `docker/caddy/Caddyfile.snippet` à ton `Caddyfile` (adapte le domaine).
2. Vérifie que le compose Caddy est bien sur `networks: proxy: external: true`.
3. Recharge Caddy : `docker exec caddy caddy reload --config /etc/caddy/Caddyfile`

```
Internet → Caddy:443 → led-display-web:80 → app:9000
Pi LED ────────────── MQTT :1883 ─────────→ mqtt
```

MQTT reste exposé sur l'hôte (`MQTT_PUBLIC_PORT`, défaut 1883) : ce n'est **pas** routé via Caddy HTTP.

> **Assets CSS/JS** : nginx sert `public/` via le volume Docker `public_assets` (sync au démarrage de `app`). Sans ça, Filament apparaît sans styles. Vérifie aussi `APP_URL=https://…` dans `.env`.
>
> **Attention VPS / Portainer** : si `compose.yaml` et `docker-compose.yml` coexistent, Compose utilise **`compose.yaml` en priorité**. Garde les deux identiques (le repo versionne les deux) ou n’en garde qu’un.

## Back-office Filament (`/admin`)

Accessible uniquement aux users `is_admin=true` (compte seed : `admin@led-display.local` / `password`).

| Section | Contenu |
|---------|---------|
| Dashboard | Stats devices (online / offline / never seen) + tableau de statut |
| Dispositifs | CRUD + capabilities JSON + commande générique MQTT + permissions |
| Utilisateurs | CRUD + onglets Profil / Mot de passe + tokens API par user |
| Mon profil | Menu utilisateur (coin) → profil + changement mot de passe |
| Tokens MCP | Vue globale + création par utilisateur (onglet Tokens sur fiche user) |
| Logs | Historique des commandes |

### Gateway MQTT générique

Chaque device a un catalogue `capabilities.commands` (params + template payload). L'agent MCP :

1. `ListDevices` → `capabilities` / `commands`
2. `InvokeDeviceCommand(device_id, command, params)` → publish MQTT

Types préremplis : `led_display` (text/image/color/clear), `relay` (power/toggle). Les tools `Display*` restent disponibles pour les écrans.

Après déploiement image :

```bash
docker compose exec app php artisan migrate --force
# Se connecter sur https://domaine/admin
```

Si la création de token échoue, créer un client Passport personal access :

```bash
docker compose exec app php artisan passport:client --personal --name="LED Personal" --no-interaction
```

Compte démo (seeder) :

- `admin@led-display.local` / `password` (admin)
- `agent@led-display.local` / `password` (permissions LED complètes)
- Device `#1` — topic `display/led`

### Sans Docker (dev)

```bash
cp .env.example .env
# Adapter DB_* (pgsql ou sqlite)
composer install
php artisan key:generate
php artisan migrate
php artisan passport:install
php artisan db:seed
php artisan serve
```

Assets front (Vite, optionnel) — Node patché requis (CVE-2026-111497) :

```bash
nvm use          # lit .nvmrc → 22.23.4+
npm install
npm run dev      # ou npm run build
```

L’image Docker de production **n’embarque pas Node** : seuls PHP-FPM + nginx servent l’app.

## Enregistrer un device / permissions

```bash
php artisan device:create "LED Cuisine" display/led/cuisine
php artisan device:grant agent@led-display.local 1 --actions=text,image,color,clear
```

API REST (Bearer Passport) :

**Mobile / utilisateur** (`auth:api`) :

- `GET /api/me` — profil
- `PATCH /api/me` — modifier nom / email
- `PUT /api/me/password` — `{ "current_password", "password", "password_confirmation" }`
- `GET /api/me/tokens` — tokens Passport actifs
- `POST /api/me/tokens` — `{ "name": "iPhone" }` → `access_token` (affiché une fois)
- `DELETE /api/me/tokens/{id}` — révoquer un token
- `GET /api/me/devices` — devices accessibles + capabilities + online/offline
- `GET /api/me/devices/{id}` — détail device
- `POST /api/me/devices/{id}/commands` — `{ "command": "power1_on", "params": {} }`
- `GET /api/me/display-logs?device_id=&limit=20` — historique (devices autorisés)
- `POST /api/auth/token` — `{ "email", "password", "device_name" }` → Bearer token
- `POST /api/auth/logout` — révoque le token courant

**Admin** :

- `CRUD /api/devices`
- `CRUD /api/users` (admin)
- `POST /api/devices/{id}/permissions` `{ "user_id": 2, "allowed_actions": ["text","clear"] }`
- `GET /api/display-logs`

## Connecter un agent MCP

1. Créer un client OAuth Passport (ou personal access token pour tests) :

```bash
php artisan passport:client --name="Claude Agent" --no-interaction
# ou token personnel :
php artisan tinker
>>> $u = App\Models\User::where('email','agent@led-display.local')->first();
>>> $u->createToken('mcp')->accessToken;
```

2. Configurer le client MCP (ex. Claude / Cursor) :

- URL : `https://VOTRE_HOST/mcp/led-display`
- Auth : Bearer token Passport (`Authorization: Bearer …`)
- OAuth discovery : routes enregistrées via `Mcp::oauthRoutes()` (voir [doc MCP OAuth](https://laravel.com/docs/mcp#oauth))

3. L'agent appelle `ListDevices` puis `DisplaySendText`.

## MQTTS (port 8883)

Le broker expose **1883** (clair, transition / Docker) et **8883** (TLS).
Laravel (`app`, `mqtt-listener`) reste en **clair interne** : `MQTT_HOST=mqtt` + `MQTT_PORT=1883`.

### 1. Certificats

```bash
chmod +x docker/mosquitto/generate-certs.sh
./docker/mosquitto/generate-certs.sh command.lha.run   # hostname = SAN du cert
```

Production : copier un fullchain/privkey Let’s Encrypt dans `storage/mosquitto/certs/`
(voir `storage/mosquitto/certs/README.md`).

### 2. Démarrer / recreeer Mosquitto

```bash
docker compose up -d --force-recreate mqtt
docker compose logs mqtt --tail=30
# firewall : ouvrir TCP 8883
```

### 3. Clients (Tasmota / Pi)

| Réglage | Valeur |
|---------|--------|
| Host | même CN/SAN que le cert (ex. `command.lha.run`) |
| Port | `8883` |
| TLS / SSL | activé |
| User / pass | `MQTT_AUTH_*` |

Auto-signé : Tasmota peut exiger le fingerprint du cert ou une option « insecure ».
Préférer Let’s Encrypt en prod.

### 4. Fermer 1883 sur Internet (après migration)

Firewall : n’autoriser plus 1883 depuis l’extérieur (garder 8883).
Optionnel : retirer le mapping `"${MQTT_PUBLIC_PORT:-1883}:1883"` du compose.

## Listener de statut (optionnel)

Le listener met à jour `devices.status` / `last_seen_at` (dashboard online/offline) :

- JSON sur `status_topic` ou `{mqtt_topic}/status` (écrans LED)
- Tasmota : `tele/{topic}/STATE|SENSOR` (JSON), `tele/{topic}/LWT` (`Online`/`Offline`), `stat/{topic}/POWER`
- **Éléments custom** (`capabilities.status_items`) : un ou plusieurs topics par device (ex. Shelly `…/status/input:0` → `status.door`)

Matching Tasmota : slug dans `mqtt_topic` (ex. `cmnd/tasmota_XXXXXX/POWER`) ou `status_topic` = `tele/tasmota_XXXXXX/STATE`.

Exemple `status_items` (Filament → répéteur « Éléments d'état ») :

```json
[
  {
    "key": "door",
    "label": "Porte",
    "topic": "shelly1minig3-…/status/input:0",
    "path": "state",
    "map": { "true": "open", "false": "closed" }
  }
]
```

API mobile : `status_items: [{ key, label, value }]` + schéma dans `capabilities.status_items`.

Pour mettre à jour manuellement / debug :

```bash
docker compose --profile listeners up -d mqtt-listener
# ou
php artisan mqtt:listen-status --topic='display/led/+/status'
```

## Broker MQTT externe

Si Mosquitto tourne ailleurs (pas le service `mqtt` Compose), dans `.env` :

```env
MQTT_HOST=mqtt.example.com
MQTT_PORT=8883
MQTT_TLS_ENABLED=true
MQTT_TLS_CA_FILE=/etc/ssl/certs/ca-certificates.crt
MQTT_AUTH_USERNAME=...
MQTT_AUTH_PASSWORD=...
```

Puis retirez / ne démarrez pas le service `mqtt` du compose.

## Déploiement GitHub Actions → GHCR → VPS

Workflow : `.github/workflows/deploy.yml`

1. **Push `main`** (ou tag `v*`) → build image Docker → push `ghcr.io/fabienhamot/mcp_mqtt_server`
2. Déploiement SSH **optionnel** : définir la variable de dépôt `ENABLE_VPS_DEPLOY=true` et les secrets :
   - `VPS_HOST`, `VPS_USER`, `VPS_SSH_KEY`, `VPS_PORT`, `VPS_APP_DIR`, `GHCR_TOKEN`

Sur le VPS :

```bash
docker network create proxy 2>/dev/null || true
git clone git@github.com:fabienhamot/mcp_mqtt_server.git ~/mcp_mqtt_server && cd ~/mcp_mqtt_server
cp .env.example .env   # APP_URL=https://led.ton-domaine.fr, DB_*, MQTT_*
# générer passwd mosquitto + ajouter le snippet Caddy (docker/caddy/Caddyfile.snippet)
docker compose pull
docker compose up -d
docker compose exec app php artisan passport:keys --force
docker compose exec app php artisan db:seed --force
```

## Tests

```bash
php artisan test --filter=DisplayPayloadTest
```

## Structure utile

```
app/Mcp/Servers/LedDisplayServer.php
app/Mcp/Tools/*Tool.php
app/Services/{DisplayPayload,MqttPublisher,DisplayCommandService,DevicePermissionService}.php
app/Models/{Device,DeviceUserPermission,DisplayLog,User}.php
routes/ai.php          # MCP + OAuth
routes/api.php         # back-office REST
docker-compose.yml
Dockerfile
.github/workflows/deploy.yml
```

## Points à vérifier contre la doc officielle

1. **`laravel/mcp`** — attributs `#[Name]`, `#[Description]`, annotations tools (`IsReadOnly`, `IsIdempotent`), signature exacte de `Mcp::oauthRoutes()` / middleware Passport : https://laravel.com/docs/mcp
2. **Passport 13** — trait `HasApiTokens` + interface `OAuthenticatable`, guard `api` driver `passport`
3. **TLS Mosquitto 8883** — `./docker/mosquitto/generate-certs.sh` puis clients en MQTTS ; fermer 1883 public après migration
