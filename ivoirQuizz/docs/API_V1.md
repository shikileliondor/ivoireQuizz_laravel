# IvoireQuiz API V1

Base URL: `/api/v1`

Toutes les réponses suivent le format standard:

```json
{ "success": true, "message": "Succès", "data": {} }
```

```json
{ "success": false, "message": "Erreur", "errors": {} }
```

## Authentification

Utiliser `Authorization: Bearer <token>` pour tous les endpoints sauf `POST /auth/register` et `POST /auth/login`.

### POST /auth/register
Body:
```json
{ "pseudo": "Azziz", "name": "Azziz", "username": "azziz", "email": "azziz@test.com", "phone": "0700000000", "password": "password123", "password_confirmation": "password123" }
```
`pseudo` ou `name` est obligatoire ; sans `pseudo`, il est calculé à partir de `name`. Règles : voir « Pseudo public » dans `docs/API.md`.
Succès: retourne `user` (avec `pseudo`) et `token`.

### POST /auth/login
Body:
```json
{ "email": "azziz@test.com", "password": "password123" }
```
Succès: retourne `user` et `token`.

### POST /auth/logout
Révoque le token courant.

### GET /me
Retourne le profil joueur, dont `pseudo`.

### PUT /me
Body: `{ "pseudo": "Azziz-07" }`. Modifie le pseudo public (3 à 15 lettres, chiffres, `_` ou `-` ; pas unique). Retourne l'utilisateur au même format que `GET /me`, ou `422` avec « Le pseudo doit contenir 3 à 15 caractères (lettres, chiffres, _ ou -). »

## Carte et progression

### GET /game/map
Retourne régions, villes, niveaux actifs, progression utilisateur et position courante. Les bonnes réponses ne sont jamais retournées.

Chaque ville inclut `image_url`, une URL absolue HTTPS vers son image ou `null` si aucun fichier n'est disponible. Les images sont servies depuis le disque Laravel `public`.

Extrait de réponse :
```json
{
  "success": true,
  "message": "Carte du jeu.",
  "data": {
    "regions": [{
      "cities": [{
        "id": 3,
        "name": "Yopougon",
        "image_url": "https://laravelquizz.studiobeyam.net/storage/cities/yopougon.jpg"
      }]
    }],
    "current_position": {"region_id": 1, "city_id": 3, "level_id": 12}
  }
}
```

Une ville sans image retourne `"image_url": null` et reste incluse dans la carte. Les images des villes sont envoyées depuis l'admin (fiche ville) et stockées dans `storage/app/public/cities/`, chemin enregistré dans `cities.image`. Les fichiers du disque `public` sont servis sous `/storage/…` : directement par Apache si le lien `public/storage` existe (`php artisan storage:link`), sinon par Laravel (`PublicStorageController`), ce qui est le cas sur l'hébergement FTP. Voir `docs/CITY_IMAGE_CREDITS.md` pour les sources et licences.

### GET /regions
Liste des régions.

### GET /regions/{region}
Détail région avec villes, niveaux et progression.

### GET /cities/{city}
Détail ville avec niveaux et progression.

### GET /levels/{level}
Détail niveau sans réponses correctes. La réponse inclut aussi `city`, la ressource de la ville du niveau avec son `image_url`.

## Sessions de jeu

### POST /levels/{level}/start
Body:
```json
{ "mode": "level" }
```
Vérifie vies et déblocage, crée la session et retourne questions/réponses sans `is_correct`.

### GET /game-sessions/history
Query: `page`, `per_page`, `status`, `mode`. Retourne l'historique paginé.

### GET /game-sessions/{session}
Retourne une session appartenant au joueur authentifié.

### POST /game-sessions/{session}/answer
Body:
```json
{ "question_id": 1, "answer_id": 3, "response_time": 8 }
```
Succès:
```json
{ "success": true, "message": "Réponse enregistrée.", "data": { "is_correct": true, "correct_answer_id": 3, "points_earned": 10, "xp_earned": 5, "explanation": "...", "session_score": 120 } }
```
Le backend calcule `is_correct`, points et XP.

### POST /game-sessions/{session}/finish
Termine une session active si toutes les questions ont reçu une réponse. Retourne score, accuracy, récompenses et statut, plus les félicitations ci-dessous.

### Félicitations de fin de partie
`POST /api/sessions` (partie rapide), `POST /game-sessions/{session}/finish` (Campagne) et `POST /league/games/{game}/finish` (Ligue) ajoutent trois champs dans `data`, à côté des champs existants :

```json
{
  "unlocked_badges": [{ "id": "quiz_veteran", "name": "Quiz passionné", "description": "10 parties jouées" }],
  "streak": { "current": 5, "longest": 12, "extended_today": true },
  "city_completed": { "name": "Bouaké", "next_city_name": "Yamoussoukro" }
}
```

- `unlocked_badges` : badges débloqués par cette partie, sinon `[]`. Un badge n'est annoncé qu'une fois ; il reste acquis sur `GET /api/achievements` même si sa condition ne l'est plus.
- `streak` : jours d'affilée avec au moins une partie terminée (tous modes, Ligue comprise). `extended_today` vaut `true` seulement pour la première partie du jour (Africa/Abidjan, même date que l'UTC du serveur).
- `city_completed` : seulement en Campagne, quand cette partie termine la ville (ville terminée pour la première fois). `next_city_name` est la ville suivante sur la carte, `null` après la dernière. Sinon `null`, aussi en partie rapide et en Ligue.

Une partie déjà enregistrée (`client_id` renvoyé) renvoie `[]`, la série actuelle avec `extended_today: false` et `null`. Un second appel à `/league/games/{game}/finish` renvoie exactement la même réponse que le premier.

`GET /api/auth/me` renvoie `data.level` (entier, 1 au départ), calculé sur l'XP : l'app félicite un passage de niveau.

### POST /game-sessions/{session}/abandon
Marque la session `abandoned`; aucune récompense.

## Vies et streak

### GET /lives
Retourne `lives`, `max_lives`, `next_life_at`, `can_play` après régénération.

### GET /streak
Retourne `current_streak`, `longest_streak`, `last_played_date`, `streak_freezes`.

## Ligue

### GET /league/current
Retourne ligue, saison, XP et rang du joueur.

### GET /league/ranking
Query: `limit` (défaut/max 50). Retourne rang, nom, pseudo, avatar et XP; jamais email/téléphone des autres joueurs.

## Coffres

### GET /chests
Query optionnel: `status=available|opened|locked`.

### POST /chests/{userChest}/open
Ouvre un coffre disponible appartenant au joueur. Retourne `xp`, `coins`, `gems`, `collectible`.

## Collection

### GET /collection
Retourne personnalités et monuments avec statut `is_unlocked`, rareté, région/ville.

### GET /collection/personalities
Filtre personnalités.

### GET /collection/monuments
Filtre monuments.

## Passeport

### GET /passport
Retourne les tampons de régions obtenus, `completed_at` et progression disponible par région.

## Signalement de question

### POST /questions/{question}/report
Body:
```json
{ "reason": "wrong_answer", "message": "La bonne réponse semble incorrecte." }
```
Reasons: `wrong_answer`, `typo`, `inappropriate`, `duplicate`, `other`. Un même utilisateur ne peut pas spammer la même question dans une fenêtre de 24h.

## Mode Chrono et aides en pièces

Les nouvelles parties chronométrées utilisent `mode=chrono`. La réponse de démarrage contient
`seconds_per_question` et `helpers`, copie immuable des réglages définis dans le panel admin.
Les anciennes sessions `mixed` restent lisibles pour préserver l'historique.

### POST /game-sessions/{session}/questions/{question}/hint

Achète l'indice de la question active. Le prix est déterminé par le serveur. En mode Chrono,
`timer_paused_until` indique jusqu'à quand le frontend peut arrêter le compteur.

```json
{
  "success": true,
  "data": {
    "hint": "Cette ville est située au centre du pays.",
    "cost": 30,
    "coins_balance": 470,
    "timer_paused_until": "2026-11-05T12:00:05.000000Z"
  }
}
```

### POST /game-sessions/{session}/questions/{question}/skip

Débite le prix configuré et termine la question avec le statut `skipped`, sans point ni XP.

```json
{
  "success": true,
  "data": { "status": "skipped", "cost": 50, "coins_balance": 420 }
}
```

Ces routes exigent Sanctum. Une aide déjà utilisée ou une question terminée retourne `409` ;
un solde insuffisant retourne `422`. Le client n'envoie jamais le prix ni le nouveau solde.

## Mode invité (jouer d'abord, sauvegarder ensuite)

- `POST /api/v1/auth/guest` (sans jeton, 10 par heure et par IP) crée un compte invité : `201` avec `{ user, token, token_type }`,
  `user.is_guest = true`, pseudo `Joueur{id}`, sans e-mail et sans cadeau de bienvenue. L'app garde le jeton : c'est la seule clé du compte.
- Un invité peut jouer à tout en solo (lancement rapide, campagne, quiz du jour, hors ligne, classements).
  Les amis et les défis (`/api/friends*`, `/api/challenges*`) lui répondent `403` avec `errors.reason = guest_account` : l'app propose alors de sauvegarder.
- `POST /api/v1/auth/guest/save` (jeton de l'invité) avec `email`, `password` (6 caractères minimum, un seul champ) et `pseudo` (facultatif).
- `POST /api/v1/auth/guest/save-google` (jeton de l'invité) avec `id_token`.
- Une sauvegarde réussie renvoie `{ user, welcome_coins }` : c'est le **même compte** (pièces, XP, progression gardées), `is_guest` passe à `false`,
  et le cadeau de bienvenue est versé à ce moment-là. Le jeton reste valable.
- Refus `409` : `errors.reason = already_saved` (compte déjà sauvegardé) ou `account_exists` (ce compte Google ou cet e-mail existe déjà :
  l'app propose de se connecter, la progression invitée n'est pas fusionnée). E-mail déjà pris par la sauvegarde par e-mail : `422`.
- Un invité sans aucune partie depuis 90 jours est supprimé automatiquement (`guests:prune`, chaque nuit).

Mot de passe des joueurs (inscription, sauvegarde, réinitialisation, changement) : 6 caractères minimum, sans obligation de lettres
et de chiffres, saisi une seule fois. `password_confirmation` n'est vérifié que s'il est envoyé.

## Jeu hors ligne

Trois modes se jouent sans réseau : le lancement rapide, le quiz du jour et la campagne de la ville
en cours. L'app télécharge un paquet quand elle a du réseau, joue en local, garde chaque partie
terminée dans une file d'attente, puis l'envoie au retour du réseau. Ligue, coffres, défis et
classements restent en ligne. Les indices et les passes (payés en pièces) ne sont pas proposés hors ligne.

**Règles de la file d'attente (côté app)**

- Chaque partie reçoit un `client_id` (UUID v4) au moment où elle se termine, et ne le change plus.
- `played_at` : date et heure de fin de la partie, en ISO 8601. Elle doit dater de moins de 7 jours et
  ne pas être dans le futur (5 minutes de marge pour l'horloge du téléphone).
- Envoyer les parties **une par une, dans l'ordre où elles ont été jouées**, et **vider la file avant
  toute partie en ligne** : une étape gagnée hors ligne débloque l'étape suivante seulement quand elle
  est rejouée sur le serveur.
- `201` (partie enregistrée) ou `200` (déjà reçue, rien n'est repayé) : retirer la partie de la file.
- `422` : la partie est refusée (`errors.reason`, ou erreur de validation). La retirer aussi et prévenir le joueur.
- `401`, `429`, `5xx` ou pas de réseau : garder la partie et réessayer plus tard.
- Pièces, points, XP et série suivent les règles d'une partie en ligne. La série compte le jour de
  `played_at`. La limite de pièces par jour et le bonus de première partie du jour comptent le jour de
  l'envoi. Le bonus du quiz du jour n'est payé que si la partie est envoyée le jour même.

### GET /api/quiz/offline-pack (lancement rapide)

Toutes les questions actives du lancement rapide, en texte seul (ni logos ni images), au format de
`GET /api/quiz/questions` (`options[].is_correct` compris). S'y ajoute le quiz du jour, valable
seulement à la date `daily.date`. Télécharger ce paquet ne démarre aucune partie.

```json
{ "success": true, "data": { "generated_at": "…", "chrono_seconds": 10, "questions": [ … ], "daily": { "date": "2026-12-07", "questions": [ … ] } } }
```

La partie se renvoie avec la route habituelle `POST /api/sessions`, plus deux champs :
`client_id` et `played_at`. Réponse `201`, ou `200` avec la même partie si elle a déjà été reçue.

### GET /api/v1/offline/cities/{city}/pack (campagne)

Uniquement pour une ville débloquée, sinon `422` avec `errors.reason = city_locked`. Le paquet
contient toutes les étapes actives de la ville avec leur état (`is_unlocked`, `is_completed`, `stars`),
leurs questions et les bonnes réponses (`answers[].is_correct`), les vies (`lives`, `max_lives`,
`next_life_at`, `regeneration_minutes`) et les réglages du chrono (`chrono.questions`,
`chrono.seconds_per_question`).

Hors ligne, l'app applique elle-même les règles du serveur :
- jouer seulement une étape débloquée, et débloquer l'étape suivante après une victoire
  (`accuracy >= passing_score`) ;
- en mode `level`, poser toutes les questions de l'étape ; en mode `chrono`, en tirer `chrono.questions` ;
- retirer une vie après une défaite, et bloquer le jeu à 0 vie (une vie revient toutes les
  `regeneration_minutes` minutes).

### POST /api/v1/offline/game-sessions (campagne)

```json
{
  "client_id": "6f1c1a52-…",
  "level_id": 12,
  "mode": "level",
  "played_at": "2026-12-07T18:42:10+00:00",
  "answers": [ { "question_id": 301, "answer_id": 1204, "response_time": 6 } ]
}
```

Le serveur rejoue la partie comme une partie en ligne (démarrage, réponses, fin) : il revérifie le
déblocage de l'étape, les vies, les temps de réponse et chaque réponse. `answer_id: null` compte comme
une absence de réponse. La partie doit reprendre au moins la moitié des questions actuelles de l'étape.

Réponse `201`, ou `200` avec `already_synced: true` si la partie a déjà été reçue :

```json
{ "success": true, "data": { "id": 88, "client_id": "6f1c1a52-…", "level_id": 12, "status": "completed", "score": 50, "accuracy": 100, "correct_answers": 5, "wrong_answers": 0, "rewards": { "xp": 40, "coins": 35, "gems": 0 }, "finished_at": "…", "already_synced": false } }
```

Refus `422`, avec `errors.reason` :

| `reason` | Cause |
|---|---|
| `level_locked` | L'étape n'était pas débloquée sur le serveur. |
| `no_lives` | Plus de vie sur le serveur au moment de l'envoi. |
| `invalid_game` | Questions d'une autre étape, réponse étrangère, temps de réponse hors limite, etc. |

## Rate limiting

- Auth: 5/min
- API authentifiée: 120/min
- Start game: 10/min
- Answer quiz: 30/min
- Open chest: 10/min
- Report question: 5/min

## Notes sécurité

- Sanctum protège toutes les routes sauf register/login.
- Ownership vérifié pour sessions et coffres.
- Flutter n'envoie jamais score, XP, coins, gems, accuracy ou `is_correct`.
- `AnswerResource` ne retourne pas `is_correct`.
- Les tentatives suspectes sont loggées côté backend.
