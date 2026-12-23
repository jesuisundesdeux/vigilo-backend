# Fonctionnement

Un citoyen signale un problème (vélo sur une piste cyclable, trottoir encombré…) depuis l'application :
une **observation** avec une photo, une position, une adresse, une **catégorie** et un commentaire.

1. **Création** : `create_issue.php` enregistre l'observation et renvoie un `token` (identifiant public)
   et un `secretid` (secret de l'auteur, pour ajouter la photo ou supprimer l'observation).
2. **Photo** : `add_image.php` reçoit la photo, la valide, la redimensionne (1024 px max) et, si un
   serveur de floutage est configuré, la fait flouter (visages, plaques). L'observation est alors complète.
3. **Modération** : un modérateur approuve (`approved = 1`) ou refuse (`approved = 2`) l'observation
   depuis l'admin ou l'API. Tant qu'elle n'est pas approuvée, elle n'est pas listée (sauf réglage
   « Observations non modérées ») et sa photo n'est visible que pixelisée (ou image de substitution selon ce
   réglage, voir « Photos, pixelisation et floutage »).
4. **Suivi** : l'observation passe par des **statuts** (0 nouvelle, 2 prise en compte, 3 en cours de
   résolution, 4 indiquée comme résolue, 1 résolue). Les citoyens déclarent une **résolution**
   (`create_resolution.php`, avec photo) que l'admin valide ; les comptes **citystaff** (services d'une
   ville) mettent à jour les observations de leurs villes.

Une instance peut couvrir plusieurs zones géographiques : les **scopes** (une agglomération, un département…),
chacun avec ses limites (rectangle hors duquel les observations sont refusées), son centre de carte et son contact.
Les catégories nationales sont communes à toutes les instances ([vigilo-conf](https://github.com/jesuisundesdeux/vigilo-conf)) ;
chaque instance peut en désactiver et ajouter les siennes (voir [Catégories](#catégories)).

## Rôles

| Rôle | Accès |
|---|---|
| `admin` | Tout : observations, résolutions, problèmes, villes, comptes, scopes, catégories, réglages, webhooks, journal, mises à jour. Clé API pour l'approbation et la modification par l'API. |
| `moderator` | Modération (approbation, modification, suppression) depuis l'application web (mode admin) et par l'API, avec sa clé ; pas d'accès au panneau d'administration. |
| `citystaff` | Panneau d'administration limité à l'accueil, aux observations et aux résolutions des villes associées au compte (statuts « prise en compte », « en cours »), et à la consultation des problèmes qui ont des observations dans ces villes. |
| `guest` | Compte sans droit (en attente d'attribution). |

Chaque compte a une **clé API**, générée à sa création et régénérable dans l'admin (page **Comptes**), affichée une seule
fois (seule son empreinte est enregistrée), avec une date de fin facultative ; elle est envoyée dans l'en-tête `X-Vigilo-Key`
(ou le paramètre `key`) aux appels qui le demandent : c'est la clé que le modérateur saisit dans l'application web. Un compte
sans login ne sert qu'avec sa clé. Les comptes qui se connectent au panneau (`admin`, `citystaff`) peuvent activer une **double
authentification** (facultative). Un `citystaff` ne modifie une résolution que si toutes ses observations sont dans ses villes.
Panneau d'administration et ajout de modérateurs : [guide d'administration](https://vigilo.city/fr/documentation/administration/) sur vigilo.city.

## Catégories

Les catégories nationales sont communes à toutes les instances ([vigilo-conf](https://github.com/jesuisundesdeux/vigilo-conf)).
Dans l'admin (page **Catégories**), chaque instance peut en désactiver (elles ne sont plus proposées, les observations
existantes gardent leur catégorie) et ajouter les siennes (numéros à partir de 1000, nom, nom anglais, couleur,
résolvable, active) ; une catégorie de l'instance utilisée par des observations ne peut pas être supprimée, seulement
désactivée. La liste de l'instance est publiée sur `get_categories.php` (format de `categorielist.json`), que
l'application web utilise ; les applications qui ne la lisent pas utilisent la liste nationale.

## Problèmes

Les administrateurs regroupent des observations sous un **problème** (page **Problèmes** de l'admin, issue #327) :
par exemple « Stationnement sur la piste cyclable de l'avenue X ». Un problème a un titre, une description, une ou
plusieurs **catégories** (nationales ou de l'instance), une **zone** (cercle ou polygone tracé sur la carte, ou une
ou plusieurs **rues**), une
**période** (début, fin facultative), une **priorité** (basse, normale, haute, critique) et un **statut** (ouvert, en
cours, en attente, résolu, clos).

Une observation correspond à un problème si elle est **publiée**, de l'**une** de ses catégories (toutes s'il n'en a
aucune), dans sa zone et
dans sa période (date de l'observation). Une observation appartient à un seul problème. Pour une zone de rues,
l'adresse de l'observation doit être dans l'une des rues (sans tenir compte des majuscules, des accents ni du numéro)
et, si la rue précise une ville, dans cette ville (ville de l'adresse, ou ville de l'observation).

Sur la fiche d'un problème, le **rattachement des observations existantes** se fait en deux temps : **Compter**
(aucune modification : observations correspondantes, déjà rattachées, à rattacher, dans un autre problème), puis
**Rattacher** (avec confirmation), qui refait le calcul et ne rattache que les observations qui ne sont dans aucun
problème : une observation d'un autre problème n'est jamais déplacée, elle est signalée pour être arbitrée (la
détacher de l'autre problème puis la rattacher). Recommencer ne rattache rien de plus. Une observation publiée peut
aussi être rattachée à la main (par son token, même hors des critères) ou détachée. À la création d'un problème, ce comptage est fait
aussitôt et présenté dans une fenêtre qui propose de rattacher les observations trouvées.

**Rattachement automatique** : quand une observation est publiée (approbation dans l'admin ou par l'API, ou photo
reçue après l'approbation), elle est rattachée au problème **actif** (ouvert, en cours, en attente) qui lui correspond
s'il n'y en a qu'un. Si plusieurs correspondent, elle n'est pas rattachée et apparaît dans le cadre **À arbitrer** de
la page Problèmes, où l'administrateur choisit son problème. Une observation déjà rattachée n'est jamais changée.

Quand un problème est **résolu**, sa fiche propose de passer ses observations publiées en résolues : celles qui ne
sont dans aucune résolution sont regroupées dans une nouvelle résolution « Résolue » datée du jour, et les résolutions
qui contiennent les autres passent à « Résolue » (y compris leurs observations hors du problème, signalées avant de
confirmer). Rien n'est fait sans confirmation.

Le rattachement des observations existantes ignore les observations **archivées** et, depuis la 0.0.37, les
observations **résolues** (dans une résolution « Résolue »), sauf si la case « Inclure les observations archivées »
ou « Inclure les observations résolues » est cochée ; une observation résolue n'est pas non plus rattachée
automatiquement à sa publication, ni proposée dans les suggestions (filtre « Observations résolues », non par défaut). Le bouton **Diffuser** d'un problème appelle les webhooks de l'événement
`problem.broadcast` (par exemple pour transmettre le problème à la collectivité) et le passe « En attente » ; il est
grisé tant qu'aucun webhook actif ne suit cet événement.

La fiche d'un problème permet aussi de changer son statut et sa priorité, et d'y écrire des **notes de suivi** (même
table que les notes des observations ; bouton « Notes » de l'encart principal). Une note est **privée** par défaut :
seulement dans l'admin, jamais publiée ni reprise dans les rapports. Une note non privée figure dans les rapports et peut
marquer un **jalon** (libellé et date : visite terrain, rendez-vous en mairie…), numéroté sur la frise chronologique de
la fiche et des rapports (0.0.37).

**Séparer et fusionner** : depuis la fiche, des observations cochées peuvent être déplacées vers un nouveau problème
(copie du problème, dont il faut ensuite ajuster la zone pour que les nouvelles observations ne correspondent pas aux
deux) ou vers un autre problème. Un problème peut aussi être fusionné dans un autre : ses observations et ses notes y
passent, ses catégories s'y ajoutent (toutes si l'un des deux n'en a pas), la période couvre les deux, la zone du problème choisi est gardée, et il est
supprimé. L'accueil de l'admin affiche le nombre de problèmes et la part des observations publiées rattachées.

**Rapport d'un problème** : le bouton « Rapport » de la fiche produit un rapport imprimable (PDF par l'impression du
navigateur), en document ou en diaporama, qui analyse ses observations : quand (période, rythme, tendance récente, jours
et heures) et où (carte, dispersion autour de leur centre, rues, points chauds, observations hors de la zone), avec
des constats rédigés, et le suivi (notes non privées, jalons sur la frise). Il ne contient jamais les notes privées ; un compte citystaff n'y voit que les observations de
ses villes.

**Suggestions** : sur demande, la page Problèmes propose les groupes d'observations publiées sans problème, de même
catégorie et proches (même méthode que les lieux récurrents des rapports), selon les réglages de la page Configuration
(nombre minimal, distance, période). Une suggestion ouvre un formulaire de création prérempli (titre, catégorie,
cercle couvrant le groupe, date de début) ou peut être ignorée ; aucun problème n'est créé automatiquement.

**Rapport** : les sections du rapport pour une collectivité se choisissent dans son formulaire. Un administrateur peut
y ajouter la section « Problèmes suivis » (problèmes ayant des observations dans le rapport, avec leur état, leur
priorité et leur nombre d'observations) et le « Détail de chaque problème » (carte, chronologie, jours et heures,
photos, date de création, statut, jalons sur la frise), sans les notes privées. Les problèmes ne sont visibles
que dans l'admin (ni API publique, ni application web) ; leur historique est dans le journal. Les comptes citystaff
les consultent en lecture seule (problèmes ayant des observations dans leurs villes, sans les notes ; les notes non privées sont dans les rapports).

## Photos, pixelisation et floutage

- Les photos sont dans `images/<token>.jpg` et `images/resolutions/<token>.jpg`, jamais servies directement
  (`.htaccess`) : elles passent par `get_photo.php`, `generate_panel.php` ou `admin/photo.php`.
- Une photo non approuvée n'est servie au public que **pixelisée** (par défaut) ou remplacée par une **image de
  substitution** (`style/image_404.jpg`) selon le réglage `vigilo_shownonapproved` (`pixelated` / `substitute`) ; le
  cache (`caches/`) ne contient que ces rendus publics, un fichier par mode. L'auteur (`secretid`) et les
  admins/modérateurs reçoivent la photo nette. Une photo approuvée ne peut plus être remplacée par son auteur.
- Le réglage `vigilo_shownonapproved` règle aussi la **liste** : `0` masque les observations non modérées au public,
  toute autre valeur (`pixelated`, `substitute`, ancienne `1`) les montre. Le réglage `vigilo_shownonapproved_notext`
  vide en plus leur commentaire et leur explication pour le public (texte conservé pour l'auteur et les modérateurs).
- Une observation sans photo répond 404 (`PHOTONOTFOUND`) sur `get_photo.php` et `generate_panel.php` ; les
  applications et l'admin affichent alors une image par défaut. `generate_panel.php` ne compose plus de panneau
  depuis la 0.0.22 : il renvoie la photo, comme `get_photo.php`.
- **Serveur de floutage** (optionnel, [`blur-server/`](../blur-server/README.md)) : s'il est configuré, chaque
  photo reçue lui est envoyée et remplacée par sa version où visages et plaques d'immatriculation sont
  masqués (modèle de détection de Panoramax, sur CPU). S'il échoue, la photo est gardée telle qu'envoyée (journalisé, en-tête `X-Vigilo-Blur: failed`) :
  la modération manuelle reste le garde-fou. Tout serveur compatible (champ multipart `picture`), comme
  [SGBlur](https://github.com/cquest/sgblur), convient.

Voir aussi le [glossaire](GLOSSAIRE.md) et l'[API REST](REST_API.md).

## Suivi des résolutions

Chaque changement d'état d'une résolution est daté (`obs_resolutions_history`). L'application web affiche ce suivi dans
l'observation (`get_resolutions.php`), avec les autres observations concernées ; la photo de la résolution n'y apparaît
qu'une fois la résolution **validée**.

## Webhooks

Le backend appelle les webhooks actifs définis dans l'admin (page **Webhooks**, réservée aux administrateurs) à chaque
**événement** auquel ils sont abonnés (un événement par webhook depuis 0.0.32 ; `{{event}}` indique lequel) :

| Événement | Quand | Variables |
|---|---|---|
| `observation.created` | Nouvelle observation, à la réception de sa photo (`add_image.php`), avant modération : par exemple pour prévenir les modérateurs | observation (`approved` = 0 ; `photo_url` pixelisée) |
| `observation.approved` | Publication (passage à `approved = 1`, admin ou `approve.php`) | observation |
| `observation.disapproved` | Refus (passage à `approved = 2`, admin ou `approve.php`) | observation |
| `resolution.created` | Résolution déclarée dans l'application (`create_resolution.php`, état 4 ; la photo arrive ensuite) ou créée dans l'admin (état 2) | résolution + sa première observation |
| `resolution.status_changed` | Changement d'état d'une résolution dans l'admin (unitaire, groupé ou formulaire) | résolution + sa première observation, `resolution_previous_status` |
| `problem.broadcast` | Bouton **Diffuser** d'un problème (page Problèmes de l'admin, 0.0.34) ; le problème passe « En attente » | problème (`problem_*`) + sa dernière observation |

Chaque événement n'est envoyé qu'au changement d'état (pas de nouvel appel si l'observation est déjà publiée ou
refusée, ni pour une nouvelle photo de la même observation). Pour une résolution, `resolution_token`,
`resolution_status` (et `resolution_status_name`), `resolution_comment`, `resolution_date`, `resolution_photo_url` et
`resolution_observations` (identifiants des observations liées) s'ajoutent aux variables de l'observation, qui sont
celles de la première observation liée ; elles sont vides pour les événements d'observation.

- **appel** : méthode (POST, PUT, PATCH, GET), URL, en-têtes (`Nom: valeur`, un par ligne) et corps ;
- **variables** `{{nom}}` utilisables partout, remplacées par les champs de l'observation : `event`, `event_label`
  (nom de l'événement, comme dans l'admin), `event_description` (l'action en une phrase, par exemple « Observation
  ABCD1234 publiée : Véhicule ou objet gênant, Rue de la Gare (Montpellier). » ou « Résolution R123 : En cours de
  résolution → Résolue (2 observations). »), `token`,
  `observation_url` (lien vers l'application web), `photo_url` (`generate_panel.php`, public, pixelisée tant que
  l'observation n'est pas approuvée), `photo_full_url` (photo d'origine même avant modération, lien signé valable
  7 jours, pour les modérateurs), `comment`, `explanation`, `categorie`,
  `categorie_name`, `categorie_code` (code de la catégorie dans l'outil appelé, défini dans la **correspondance des
  catégories** du webhook), `address`, `cityname`, `scope`, `lat`, `lon`, `time` (timestamp), `date` (ISO 8601), `status`,
  `approved`, `instance_name`, `instance_url`, et les variables `resolution_*` ci-dessus ;
- **échappement** selon l'emplacement : encodées dans l'URL et un corps « formulaire », échappées JSON dans un corps
  JSON (écrire `"{{comment}}"` entre guillemets ; le corps est vérifié à l'enregistrement), sans saut de ligne dans
  les en-têtes, telles quelles dans un corps texte ;
- **envoi** : en parallèle, après la réponse à l'application (dans l'admin, les échecs sont affichés), avec un délai maximal de 5 secondes (`VIGILO_WEBHOOK_TIMEOUT`) ; pas de nouvel essai
  automatique. Les 500 derniers envois (code HTTP, erreur, durée, début de la réponse) sont visibles dans l'admin ;
  « Enregistrer et tester » envoie la requête du premier événement coché avec la dernière observation publiée (ou la
  dernière résolution) ;
- **correspondance des catégories** : pour chaque catégorie, le code attendu par l'outil appelé (par exemple le
  `service_code` Open311), disponible dans `{{categorie_code}}` ; avec l'option « N'envoyer que les observations des
  catégories qui ont un code », les autres observations ne déclenchent pas ce webhook ;
- **filtres par catégorie et par ville** : un webhook peut être limité à certaines catégories et à certaines villes
  (ou aux observations sans ville référencée) ; aucune case cochée : toutes. Une résolution déclenche le webhook si
  l'une de ses observations correspond.

Le menu **Modèle** du formulaire préremplit les champs pour Mastodon, Slack / Mattermost, Discord, Bluesky, Open311 et
Redmine (détails dans [WEBHOOKS.md](WEBHOOKS.md)), ou les vide.

Exemple de corps JSON :

```json
{"token": "{{token}}", "url": "{{observation_url}}", "photo": "{{photo_url}}",
 "categorie": "{{categorie_name}}", "comment": "{{comment}}", "lat": {{lat}}, "lon": {{lon}}}
```
