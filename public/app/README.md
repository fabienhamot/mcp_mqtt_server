# PWA « Commande » — accès au serveur LED Display / MQTT

PWA sans build (HTML + JS natif) pour piloter, depuis Android et iOS, les appareils
du serveur `led-display-server` (écran LED, prises Tasmota, Shelly garage).

## Architecture

```
Téléphone (PWA) ──HTTPS + Bearer──▶ API Laravel (command.lha.run) ──MQTT──▶ Mosquitto ──▶ Pi / Tasmota / Shelly
```

La PWA ne parle pas MQTT directement : Mosquitto n'a pas de listener WebSockets
(ports 1883 / 8883 uniquement) et l'API applique déjà l'authentification
(Passport), les droits par appareil et le journal des commandes. Elle utilise
les mêmes routes que le client Flutter :

| Action | Route |
|---|---|
| Connexion | `POST /api/auth/token` `{email, password, device_name}` |
| Appareils et état | `GET /api/me/devices` (rafraîchi toutes les 10 s) |
| Commande | `POST /api/me/devices/{id}/commands` `{command, params}` |
| Déconnexion | `POST /api/auth/logout` |

Les formulaires de commande sont générés à partir de `capabilities.commands[*].params`
renvoyés par l'API : ajouter une commande côté serveur la fait apparaître dans la PWA.
`shutdown`, `reboot`, `reboot_load`, `update`, `pulse`, `all_on`, `all_off` demandent confirmation.

## Fichiers

- `index.html` : coque + balises iOS (`apple-touch-icon`, `apple-mobile-web-app-*`)
- `manifest.webmanifest` : installation (nom, icônes, `display: standalone`)
- `sw.js` : service worker, cache de l'interface ; les appels `/api/` ne sont jamais mis en cache
- `api.js` : client REST, jeton stocké dans `localStorage`
- `app.js` : interface (connexion, liste, formulaires de commande)
- `icons/` : icônes 192, 512, maskable, apple-touch (provisoires)

## Hébergement

HTTPS obligatoire (service worker). Deux options :

1. **Même domaine que l'API (recommandé)** : copier le dossier dans
   `led-display-server/public/app/` → `https://command.lha.run/app/`. Aucun souci de CORS.
2. **Autre domaine** : l'API doit autoriser cette origine en CORS sur `api/*`
   (Laravel 12 l'autorise par défaut sans `config/cors.php`, à vérifier en prod).

Test local : `python3 -m http.server 8080` dans ce dossier, puis http://localhost:8080
(localhost est accepté sans HTTPS ; l'API distante doit alors accepter l'origine en CORS).

## Points à valider sur téléphone

- Android (Chrome) : invite d'installation, icône maskable, ouverture plein écran.
- iOS (Safari) : Partager → « Sur l'écran d'accueil » ; le stockage d'une PWA installée
  est séparé de Safari (il faut se reconnecter une fois installée).
- Hors ligne : l'interface s'ouvre, les commandes affichent « Pas de connexion réseau ».
