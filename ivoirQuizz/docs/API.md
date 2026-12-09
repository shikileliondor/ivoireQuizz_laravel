# API IvoirQuizz — Phase 1

Base URL : `/api/v1`

## Connexion Google (Flutter)

`POST /auth/google` est public et soumis à la limite `5/minute` par adresse IP. Flutter envoie le **ID token** Google obtenu après la connexion, jamais le simple identifiant de compte ni un access token.

```json
{ "id_token": "<Google ID token>" }
```

Le serveur vérifie la signature, l'expiration et l'audience du jeton. Il retrouve ou crée le compte et retourne `data.user`, `data.token`, `data.token_type` (`Bearer`) et `data.created`. Le client conserve le token Sanctum et l'envoie ensuite avec `Authorization: Bearer <token>`.

Configurer `GOOGLE_CLIENT_ID` sur le serveur avec le Client ID OAuth **Web** utilisé comme audience serveur par l'application Flutter (`serverClientId`). Ce Client ID est public; aucun secret OAuth ne doit être embarqué dans l'application mobile. Les ID tokens d'une autre audience sont refusés.

```dart
final response = await http.post(
  Uri.parse('$baseUrl/api/v1/auth/google'),
  headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
  body: jsonEncode({'id_token': idToken}),
);
final body = jsonDecode(response.body) as Map<String, dynamic>;
final apiToken = body['data']['token'] as String;
```

Le projet Flutter doit aussi déclarer les identifiants OAuth Android correspondant au package ID et aux empreintes de ses builds. Il n'est pas présent dans ce dépôt.

Les routes protégées utilisent l’en-tête `Authorization: Bearer <token>` et acceptent du JSON.

## Format des réponses

Succès :

```json
{
  "success": true,
  "message": "Opération réussie.",
  "data": {}
}
```

Erreur :

```json
{
  "success": false,
  "message": "Les données fournies sont invalides.",
  "errors": {
    "field": ["Message de validation."]
  }
}
```

Codes principaux : `200`, `201`, `401`, `403`, `404`, `422`, `429`.

## Parties et points : une seule définition

Tous les écrans comptent les mêmes parties et les mêmes points (`App\Services\Game\PlayerStatsService`).

- **Partie terminée** : partie rapide, quiz du jour, étape de Campagne jouée jusqu'au bout (gagnée ou perdue), défi entre amis joué, et partie de Ligue terminée avec au moins une réponse. Le badge « Vainqueur » et l'objectif « Terminer un défi entre amis » gardent en plus leurs propres règles.
- **Points d'une semaine** (lundi-dimanche) : pour chaque question, les meilleurs points de la semaine en partie rapide, quiz du jour, Campagne ou défi entre amis (une question rejouée ne rapporte pas deux fois), plus les points de Ligue versés au classement de la Ligue (bonus de temps compris).
- Un défi entre amis joué est enregistré comme partie `mode: friend_challenge`. Il prolonge la série. Il n'apparaît ni dans `GET /api/sessions`, ni dans `GET /api/v1/game-sessions/history`, ni dans `last_session` de `GET /api/home` : sa liste reste `GET /api/challenges`.
- **Points du classement général** : la somme de toutes les semaines. Ce n'est plus le total de la Campagne : celui-ci reste dans `GET /api/leaderboard/cities/{city}`.

| Endpoint | Champ | Contenu |
| --- | --- | --- |
| `GET /api/leaderboard/global` | `current_score`, `leaderboard.data[].score` | points du classement général, **tous modes** (l'app ne doit plus l'appeler « score campagne ») |
| `GET /api/leaderboard/weekly` | `weekly_points`, `leaderboard.data[].score` | points de la semaine en cours |
| `GET /api/leaderboard/friends`, `GET /api/friends` | `total_score` | points du classement général |
| `GET /api/profile/stats` | `total_games_played`, `success_rate`, `best_score`, `by_category` | parties terminées de tous les modes ; une question de Ligue sans réponse compte comme fausse |
| `GET /api/profile/stats` | `total_score` | points du classement général |
| `GET /api/achievements` | badges, objectif `weekly_games` | parties terminées de tous les modes |
| `GET /api/home` (`data.user`), `GET /api/v1/me`, `GET /api/auth/me` | `total_score` | points du classement général |
| `GET /api/home`, `GET /api/v1/me`, `GET /api/auth/me`, classements | `games_played` | parties terminées de tous les modes (recalculé par la migration `2026_12_11_000001`) |
| `GET /api/v1/me` | `friend_code` | code ami à partager |

Classements général et de la semaine : seuls les joueurs qui ont des points figurent dans `leaderboard.data`. Un joueur sans point reçoit `current_user_rank` = nombre de joueurs classés + 1 : tous les joueurs sans point sont à égalité, derrière les autres.

La colonne `users.total_score` reste un compteur brut interne (tri de l'admin). Les endpoints ci-dessus ne la renvoient plus ; elle peut encore apparaître dans les réponses de connexion et d'inscription, où l'app ne doit pas l'afficher comme score.

### Historique des parties de Ligue : `GET /api/v1/league/games`

Parties de Ligue jouées (au moins une réponse), la plus récente d'abord. `?per_page=` de 1 à 50, 15 par défaut. Reste disponible si la Ligue est désactivée.

```json
{
  "success": true,
  "message": "Historique des parties de Ligue.",
  "data": {
    "games": [
      { "game_id": 12, "finished_at": "2026-12-09T12:00:01Z", "correct_answers": 4, "total_questions": 10,
        "league_points": 40, "total_points": 40, "rank_before": 3, "rank_after": 2, "group_size": 3,
        "timer": "shared", "time_bonus_points": 0, "remaining_seconds": 30 }
    ],
    "current_page": 1, "last_page": 1, "total": 1
  }
}
```

### Ligue : chrono partagé

À partir de la saison suivant le déploiement, une partie de Ligue n'a plus 10 secondes par question : un seul chrono court pour toute la partie.

- Le chrono part à **10 s** (`start_seconds`).
- Une bonne réponse rapporte **10 points** (`points_per_correct`) et ajoute **5 s** (`bonus_seconds`).
- Une mauvaise réponse ne retire que le temps passé dessus.
- Chrono à 0 : les questions suivantes ne rapportent plus rien, même avec la bonne option.
- **Bonus de temps** : si le joueur a répondu aux 10 questions avant la fin du chrono, chaque seconde restante rapporte **1 point** (`points_per_second`). Ce bonus compte au classement de la Ligue, à la semaine et au classement général, comme les points des réponses.
- Les quatre valeurs se règlent dans l'admin (Ligue › Réglages). Chaque partie garde les valeurs du moment où elle a démarré.
- **Bascule** : la saison en cours au déploiement garde l'ancien chrono, `timer: "per_question"` (10 s par question et bonus de rapidité). Les saisons ouvertes ensuite ont le chrono partagé, `timer: "shared"`. Pour basculer tout de suite, l'admin peut utiliser « Clôturer la saison maintenant ».

**`POST /api/v1/league/games`** : la réponse contient les champs habituels, plus les règles de la partie.

```json
{ "game_id": 12, "seconds_per_question": 10, "timer": "shared", "start_seconds": 10, "bonus_seconds": 5,
  "points_per_correct": 10, "points_per_second": 1, "helpers": { … }, "coins_balance": 100,
  "questions": [ { "id": 1, "text": "…", "image_url": null, "has_hint": true, "options": [ { "id": 3, "text": "…" } ] } ] }
```

Avec `timer: "shared"`, `seconds_per_question` vaut le temps de départ. Une ancienne version de l'app qui le lit comme un temps par question continue de fonctionner.

**`POST /api/v1/league/games/{game}/ready`** (nouveau) : l'app l'appelle quand les images sont chargées et que la première question est affichée. Le chrono du serveur part à ce moment-là.
- Sans cet appel, le chrono part au démarrage de la partie.
- L'appel est sans effet après la première réponse ou s'il est répété.
- Le chrono part au plus tard 30 s après le démarrage, même si l'appel arrive plus tard.
- Réponse : `{ "game_id": 12, "remaining_ms": 10000 }`.

**`POST /api/v1/league/games/{game}/answers`** : le corps ne change pas (`question_id`, `option_id`, `time_ms` = temps passé sur la question). Avec le chrono partagé, la réponse a trois champs de plus.

```json
{ "is_correct": true, "correct_option_id": 3, "points_earned": 10, "seconds_added": 5, "remaining_ms": 12000, "time_over": false }
```

- `remaining_ms` est le chrono tenu par le serveur : l'app recale son affichage sur cette valeur à chaque réponse.
- Le serveur mesure en cumulé, depuis le départ du chrono (`ready`). Le temps consommé est la somme des `time_ms` reçus, ou le temps mesuré par le serveur moins 5 s de marge pour toute la partie si c'est plus. Il ne baisse jamais. Chaque réponse retire ce qu'elle ajoute au temps consommé.
- Des réponses qui arrivent groupées derrière un verdict lent gardent donc leur `time_ms`. Annoncer 0 ms ne fait gagner que les 5 s de marge, une seule fois par partie. Annoncer plus que le temps mesuré n'est pas refusé : cela vide seulement le chrono plus vite.
- `time_over: true` : le chrono est à 0 et l'app termine la partie (`/finish`).
- Les réponses s'envoient l'une après l'autre, dans l'ordre où le joueur répond. Le joueur passe à la question suivante sans attendre le verdict.
- Avec un indice, `time_ms` ne compte pas la pause (voir « Aides en Ligue »).

**Aides en Ligue** (chrono partagé seulement ; aucune avec l'ancien chrono). `POST /api/v1/league/games` renvoie `helpers` au format des autres modes, et `has_hint` sur chaque question :

```json
"helpers": { "hint": { "available": true, "price": 30 }, "skip": { "available": true, "price": 0 }, "pause_on_hint": true, "pause_seconds": 5 }
```

- **Passer** est gratuit et ne demande aucun appel. L'app renvoie la question en fin de partie et le joueur y revient s'il reste du temps. Les réponses peuvent donc arriver dans un autre ordre que les questions. Le `time_ms` d'une question passée cumule le temps de ses deux passages. Une question restée sans réponse compte comme fausse, et la partie n'a alors pas de bonus de temps. `skip.available` suit le réglage « Passer » des aides.
- `coins_balance` (au démarrage) : solde de pièces du joueur, pour savoir sans appel si un indice est payable.
- **Indice** : `POST /api/v1/league/games/{game}/questions/{question}/hint`, seulement sur une question avec `has_hint: true` et pas encore répondue. Une seule fois par question. Le prix suit le réglage « Indice » des aides (30 pièces par défaut), copié au démarrage de la partie.
- Réponse : `{ "hint": "…", "cost": 30, "coins_balance": 70, "pause_seconds": 5 }`.
- Le chrono s'arrête `pause_seconds` après l'achat, pendant la lecture. Le serveur retire cette pause de son propre temps mesuré. L'app la déduit du `time_ms` de la question, au plus `pause_seconds` par indice.
- La pause se règle dans l'admin, Ligue › Réglages, 5 s par défaut.
- Refus, avec `errors.reason` :

  | Code | `errors.reason` | Cause |
  | --- | --- | --- |
  | `409` | `hint_unavailable` | indices désactivés, ou ancien chrono |
  | `409` | `no_hint` | la question n'a pas d'indice |
  | `409` | `hint_already_used` | indice déjà acheté pour cette question |
  | `409` | `already_answered` | la question a déjà une réponse |
  | `409` | `time_over` | le chrono est à 0 |
  | `409` | `game_finished` | la partie est terminée |
  | `422` | `insufficient_coins` | pas assez de pièces |


**`POST /api/v1/league/games/{game}/finish`** et **`GET /api/v1/league/games`** : chaque partie renvoie aussi `timer`, `time_bonus_points` (inclus dans `league_points`) et `remaining_seconds`. Pour une partie avec l'ancien chrono, `time_bonus_points` vaut `0` et `remaining_seconds` vaut `null`. `/finish` ajoute `recap`, une entrée par question dans l'ordre de la partie :

```json
{ "question_id": 1, "text": "…", "image_url": null, "answered": true, "is_correct": false, "points": 0, "hint_used": false,
  "your_option": { "id": 4, "text": "…" }, "correct_option": { "id": 3, "text": "…" } }
```

`your_option` vaut `null` pour une question sans réponse.

### Collection : cartes gagnées en Ligue

La Collection rassemble 30 cartes ivoiriennes, en trois albums de 10 (`type`) : `personality` « Grandes figures », `monument` « Lieux et monuments », `tradition` « Traditions et saveurs ». Chaque carte a une règle de déblocage, montrée au joueur avant qu'il la gagne. Son histoire (`description` et `fun_fact`) n'est envoyée qu'une fois la carte débloquée.

Un album complet rapporte des pièces (réglage admin `collection_album_coins`, 200 par défaut), une seule fois par album, et le badge `collector` « Collectionneur ».

| Règle | Comment l'obtenir | Quand |
| --- | --- | --- |
| `league_category` | X bonnes réponses en Ligue dans une catégorie, toutes saisons comprises | à la fin de la partie qui atteint l'objectif |
| `league_division` | monter pour la première fois dans une division | à la clôture de la saison |
| `league_group_winner` | finir 1er de son groupe dans une division | à la clôture de la saison |
| aucune | au hasard, en Campagne ou dans un coffre | fin d'étape ou ouverture du coffre |

Les textes, les règles et les objectifs se modifient dans l'admin (Collection › Modifier). Les cartes ne rapportent aucun point. Les cartes et leurs textes de départ sont dans `database/data/collection_cards.php`.

**Une carte** (même format partout) :

```json
{ "id": 4, "slug": "cheick-cisse", "type": "personality", "name": "Cheick Cissé", "rarity": "rare", "image_url": null,
  "unlocked": false, "unlocked_at": null, "how_to_unlock": "Réponds juste à 10 questions Sport en Ligue.",
  "progress": { "current": 6, "target": 10 }, "description": null, "fun_fact": null }
```

- `progress` n'existe que pour une règle `league_category`, sinon `null`.
- `description` et `fun_fact` valent `null` tant que la carte est verrouillée.
- `rarity` vaut `common`, `rare`, `epic` ou `legendary`.

**`GET /api/v1/collection`** (toutes les cartes) ; `/collection/personalities`, `/collection/monuments` et `/collection/traditions` renvoient le même format, filtré par album. `albums` liste toujours les trois albums.

```json
{ "intro": "Collectionne les grandes figures, les lieux et les traditions qui font la Côte d’Ivoire. Joue en Ligue pour les débloquer.",
  "unlocked_count": 1, "total": 30, "next_card": { … },
  "albums": [ { "type": "personality", "name": "Grandes figures", "unlocked_count": 1, "total": 10, "completed": false, "reward_coins": 200 }, … ],
  "cards": [ { … } ] }
```

Les cartes sont triées par rareté (rare, puis épique, puis légendaire), puis par nom. `next_card` est la prochaine carte de Ligue à viser : la carte de catégorie la plus avancée, sinon la carte de division la plus basse, sinon celle du 1er de groupe ; `null` quand tout est gagné.

**`GET /api/v1/league`** ajoute :
- `collection` : `{ "unlocked_count", "total", "next_card" }`, pour une ligne « Prochaine carte » sur la page Ligue ;
- `last_season_result.unlocked_cards` : les cartes gagnées à cette fin de saison, avec leur histoire (« Nouvelle carte ! »).

**En jouant :**
- `POST /api/v1/league/games` ajoute `next_card` (format d'une carte, ou `null`) : la carte à viser, à montrer pendant le compte à rebours.
- `POST /api/v1/league/games/{game}/answers` ajoute `card` : après une bonne réponse, le progrès vers la carte de la catégorie de la question ; `null` après une mauvaise réponse, ou s'il n'y a plus de carte à viser dans cette catégorie.

```json
"card": { "id": 4, "name": "Cheick Cissé", "rarity": "rare", "image_url": null, "current": 3, "target": 10, "completed": false }
```

`completed: true` : l'objectif vient d'être atteint (« Carte gagnée ! »). La carte est donnée à la fin de la partie.
- Le récapitulatif de fin (`recap[]`) ajoute `card`, au même format, avec le compte atteint au moment de la réponse.

**`POST /api/v1/league/games/{game}/finish`** ajoute :
- `unlocked_cards` : les cartes gagnées par cette partie, avec leur histoire. Le tableau est vide le plus souvent.
- `completed_albums` : les albums que ces cartes complètent, `[{ "type": "tradition", "name": "Traditions et saveurs", "reward_coins": 200 }]` (« Album complet ! »). `reward_coins` vaut 0 si l'album avait déjà été récompensé : il a été complété une seconde fois après l'ajout d'une carte.

Un second appel renvoie les mêmes cartes et les mêmes albums. `last_season_result` (`GET /api/v1/league`) ajoute aussi `completed_albums`.

Notification de fin de saison (`league_season_result`) : quand la saison a donné une carte, le texte l'annonce (« Nouvelle carte : … ! ») et `data.card_ids` liste les ids des cartes, séparés par des virgules.

Une carte de catégorie dont l'objectif est atteint sans `/finish` (par exemple, partie close par la fin de saison) est débloquée au prochain `GET /api/v1/league` ou `GET /api/v1/collection`.

## Pseudo public

Chaque joueur a un `pseudo` : le nom affiché aux autres joueurs (accueil, classements, amis, défis, ligue, notifications d'amis). L'app l'affiche partout et retombe sur le prénom (premier mot de `name`) s'il vaut `null`.

- Format : `/^[\p{L}\p{N}_-]{3,15}$/u`, soit 3 à 15 lettres (accents compris), chiffres, `_` ou `-`, sans espace.
- **Pas unique** : deux joueurs peuvent avoir le même pseudo. Le code ami reste l'identifiant d'un joueur.
- Erreur de validation (`422`) : `errors.pseudo[0]` vaut « Le pseudo doit contenir 3 à 15 caractères (lettres, chiffres, _ ou -). »
- Pseudo attribué automatiquement quand le client n'en envoie pas : premier mot de `name`, nettoyé des caractères interdits et coupé à 15 caractères. S'il reste moins de 3 caractères : `Joueur<id>` (ex. `Joueur42`).
- Les comptes supprimés (anonymisés) ont `pseudo: null`.

Champs `pseudo` renvoyés :

| Endpoint | Où |
| --- | --- |
| `POST /api/auth/register`, `POST /api/auth/login`, `POST /api/v1/auth/register`, `POST /api/v1/auth/login`, `POST /api/v1/auth/google` | `data.user.pseudo` |
| `GET /api/auth/me`, `GET /api/v1/me`, `PUT /api/v1/me`, `PUT /api/v1/profile` | `data.pseudo` |
| `GET /api/home` | `data.user.pseudo` |
| `GET /api/leaderboard/global`, `/weekly`, `/cities/{city}` | `data.leaderboard.data[].pseudo` |
| `GET /api/leaderboard/friends` | `data.leaderboard[].pseudo` |
| `GET /api/friends` | `data.friends[].pseudo` |
| `GET /api/friends/requests` | `data.requests[].requester.pseudo` |
| `GET /api/challenges` | `data.challenges[].challenger_pseudo`, `opponent_pseudo` |
| `GET /api/challenges/{code}` | `data.challenger` et `data.opponent` : `{ id, name, pseudo, avatar_id }` |
| `GET /api/v1/league/ranking` | `data[].user.pseudo` |

### Inscription par l'app : `POST /api/auth/register`

```json
{ "pseudo": "Awa225", "email": "awa@example.com", "password": "password123", "password_confirmation": "password123" }
```

- `pseudo` : règles ci-dessus. `name` devient facultatif ; s'il manque, `name` prend la valeur du pseudo.
- Il faut au moins `pseudo` ou `name`.
- Les anciennes versions de l'app envoient seulement `name` : le pseudo est alors calculé à partir de `name` (voir ci-dessus).

### Connexion Google

À la création du compte uniquement, le pseudo est le prénom Google (`given_name`), nettoyé ; à défaut, le premier mot de `name` ; à défaut, `Joueur<id>`. Les connexions suivantes ne modifient jamais le pseudo, et un compte e-mail existant relié à Google garde le sien.

### Modifier son pseudo : `PUT /me`

Sanctum.

```json
{ "pseudo": "Awa-CI" }
```

Retour `200` : l'utilisateur mis à jour, au même format que `GET /me`. En cas d'erreur, `422` avec le message ci-dessus dans `message` et dans `errors.pseudo[0]`.

## Inscription

`POST /auth/register` — publique — limite `5/minute` par adresse IP.

```json
{
  "pseudo": "Awa225",
  "name": "Awa Koné",
  "username": "awa_kone",
  "email": "awa@example.com",
  "phone": "0700000000",
  "password": "password123",
  "password_confirmation": "password123"
}
```

- `pseudo` : voir « Pseudo public ». Obligatoire si `name` est absent ; sinon calculé à partir de `name`.
- `name` : facultatif si `pseudo` est fourni (prend alors la valeur du pseudo), chaîne, 100 caractères maximum.
- `username` : obligatoire, 3 à 50 caractères ASCII, lettres/chiffres/tirets/underscores, unique.
- `email` : obligatoire, valide, 191 caractères maximum, unique.
- `phone` : facultatif, 30 caractères maximum.
- `password` : au moins 8 caractères, avec lettres et chiffres, confirmation obligatoire.
- `xp`, `level`, `coins` et `status` sont interdits.

Retour `201` : utilisateur, token Sanctum et type `Bearer`.

## Connexion

`POST /auth/login` — publique — limite `5/minute` par adresse IP.

```json
{ "email": "awa@example.com", "password": "password123" }
```

Retour `200` : utilisateur et nouveau token. Les identifiants invalides retournent toujours la même erreur `401`. Un compte suspendu ou désactivé retourne `403`.

## Mot de passe oublié

`POST /auth/forgot-password` — publique — limite `3/minute` par couple email/IP et `20/heure` par IP.

```json
{ "email": "awa@example.com" }
```

La réponse `200` est volontairement identique, que l’adresse existe ou non. L’envoi est effectué avec une notification Laravel mise en queue.

## Réinitialisation

`POST /auth/reset-password` — publique — même limitation que la demande de lien.

```json
{
  "email": "awa@example.com",
  "token": "token-reçu",
  "password": "newPassword123",
  "password_confirmation": "newPassword123"
}
```

Après succès, tous les tokens API existants sont révoqués.

## Utilisateur connecté

`GET /me` — Sanctum.

Retourne le profil (dont `pseudo`), les valeurs serveur `level`, `xp`, `coins` et la progression vers le prochain niveau.

`PUT /me` modifie le pseudo : voir « Pseudo public ».

## Modification du profil

`PUT /profile` — Sanctum.

Tous les champs sont facultatifs : `name`, `pseudo`, `username`, `phone`, `avatar`, `city`, `bio`. `email`, `xp`, `xp_total`, `level`, `current_level`, `coins` et `status` sont interdits.

## Modification du mot de passe

`PUT /password` — Sanctum — limite d’authentification.

```json
{
  "current_password": "password123",
  "password": "newPassword123",
  "password_confirmation": "newPassword123"
}
```

Tous les tokens sont révoqués après succès : le mobile doit reconnecter le joueur.

## Déconnexion

- `POST /auth/logout` révoque le token courant.
- `POST /auth/logout-all` révoque tous les tokens du joueur.

## Suppression du compte

`DELETE /account` — Sanctum — limite d’authentification.

```json
{ "current_password": "password123", "confirmation": "SUPPRIMER" }
```

Les tokens sont révoqués, les données personnelles sont anonymisées, puis le compte est supprimé logiquement.

## Niveaux joueur

Les seuils sont définis dans `config/progression.php`. Le client ne peut pas modifier l’XP ou le niveau. `PlayerLevelService` recalcule automatiquement `current_level` lorsque `RewardService` accorde de l’XP.

## Test local

```bash
php artisan migrate
php artisan test
php artisan route:list --path=api/v1
```

Configurer `FRONTEND_URL` pour que les emails de réinitialisation pointent vers l’écran correspondant de l’application cliente. Une queue worker doit être active hors environnement de test.
