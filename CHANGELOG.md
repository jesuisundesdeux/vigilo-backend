# Changelog

## 0.0.45

- **`get_issues.php` indique si une observation a une photo** : nouveau champ `photo` (1, ou 0 si le fichier n'est pas sur
  le serveur), en JSON, CSV et GeoJSON. L'application web (≥ 1.25.2) affiche alors directement son image par défaut, sans
  demander une photo absente (erreurs `blocked_by_orb` dans la console du navigateur). Une photo remise en place plus
  tard est prise en compte aussitôt.
- **Image Docker en PHP 8.6** (8.5 avant), avec l'extension `mbstring`, que l'image PHP officielle ne contient plus. Le code reste
  compatible PHP 7.3 ; rien à faire sur les instances.
- **Serveur de floutage (`vigilo-blur`) : davantage de visages et de plaques trouvés.** La photo est analysée à trois
  tailles au lieu d'une et les seuils sont plus bas : sur 870 photos annotées, 91 % des visages masqués (85 % avant) et
  74 % des plaques (59 % avant). En contrepartie, un peu plus de zones masquées à tort et un traitement plus long
  (environ 0,5 s par photo au lieu de 0,3 s, toujours sans carte graphique) ; la mémoire utilisée diminue. Réglages :
  `BLUR_SIZES`, `BLUR_FACE_CONFIDENCE`, `BLUR_PLATE_CONFIDENCE`, `BLUR_FACE_THRESHOLD` (`blur-server/README.md`).
- Serveur de floutage : Python 3.14, OpenCV 5.1, NumPy 2.5 et ONNX Runtime 1.32.

## 0.0.44

### Suivi des résolutions (#388)
- **Nouvelle route `get_resolutions.php?token=`** : résolutions d'une observation publiée, avec leur état, l'historique
  de leurs changements d'état et les autres observations concernées. La **photo** n'est indiquée que lorsque la
  résolution est **validée**, et le commentaire d'une résolution déclarée dans l'application qu'une fois traitée par
  l'association ou la collectivité. L'application web l'affiche dans l'onglet « Suivi » d'une observation.
- L'historique est enregistré à partir de cette version ; pour les résolutions existantes, il commence à leur état actuel.

### Résolutions déclarées dans l'application
- **La photo d'une résolution n'est publique qu'une fois la résolution validée** (état 1), comme celle d'une
  observation : `get_photo.php` répond sinon 403 `NOTALLOWED`, sauf avec une clé modérateur. La variable
  `{{resolution_photo_url}}` des webhooks est vide jusque-là.
- Une fois la résolution traitée, son auteur ne peut plus en remplacer la photo (403 `ALREADYAPPROVED`).
- 50 observations au plus par résolution sans clé modérateur (400 `TOOMANYOBSERVATIONS`).

### Contrôle des données reçues (`create_issue.php`, `create_resolution.php`)
- Refusées avec 400 `PARAMINVALID` : coordonnées qui ne sont pas des nombres, date invalide, antérieure à 2000 ou à plus
  d'un jour dans le futur (observations et résolutions), catégorie inconnue. Une catégorie désactivée reste acceptée
  (applications pas à jour).
- Explication d'une nouvelle observation coupée à 1 000 caractères.
- Les observations existantes ne changent pas et restent modifiables.

### Clés API
- **Seule une empreinte des clés est enregistrée** : une clé n'est affichée qu'une fois, à sa création ou à sa
  régénération (page « Comptes »). Les clés existantes continuent de fonctionner sans rien changer.
- Clé acceptée dans l'en-tête **`X-Vigilo-Key`** (le paramètre `key` reste accepté) et **date de fin de validité**
  facultative par compte.
- `acl.php` donne à un modérateur, quand la clé est envoyée dans l'en-tête, un **laissez-passer temporaire pour les
  photos** (`photo_pass`, 24 heures), à la place de la clé dans l'adresse des images.
- Clés et `secretid` incorrects : 30 essais au plus par adresse IP et par 10 minutes (réponse 429 ensuite).
- `secretid` tiré au hasard sur 128 bits et retiré des messages d'erreur.

### Administration
- **Double authentification facultative** (page « Double authentification », sous le login) : code d'une application du
  téléphone à la connexion, codes de secours. Un admin peut la désactiver pour un autre compte (page « Comptes »).
- Une session s'arrête dès que le compte est supprimé, ou que son rôle, son login ou son mot de passe change ; durée
  maximale de 24 heures (8 heures sans activité, comme avant).
- Les actions des listes (approuver, supprimer…) sont envoyées en POST : plus aucune adresse ne modifie de données. Un
  lien d'action enregistré en favori ne fonctionne donc plus.
- Politique de sécurité du contenu (CSP) pour les scripts, et `Strict-Transport-Security` quand l'admin est en https.
- **Avertissement sur l'accueil** quand un proxy inverse n'est pas déclaré (`VIGILO_TRUSTED_PROXIES`).
- Comptes citystaff : photo d'une résolution limitée à leurs villes ; une résolution ne se modifie que si **toutes** ses
  observations sont dans leurs villes (consultation sinon).

### Réglages facultatifs (page « Configuration », désactivés par défaut)
- Nombre maximal de photos envoyées par adresse IP (`vigilo_ratelimit_photo`), dimensions maximales d'une photo
  (`vigilo_photo_max_megapixels`) et tailles d'image servies limitées à 150, 400, 800 et 1 024 pixels
  (`vigilo_panel_fixed_sizes`).

### Sauvegardes et journaux
- Les sauvegardes faites avant une mise à jour (hébergement classique) sont rangées **hors du site web** quand
  l'hébergement le permet, sinon dans `caches/updates/` ; dans les deux cas, dans un dossier au nom impossible à deviner et
  réservé au compte du serveur web. Celles qui existent y sont déplacées à l'ouverture de l'accueil ou de la page
  « Mises à jour », qui indique leur emplacement.
- Les commentaires et explications des observations ne sont plus écrits dans le journal PHP.

### Divers
- Les téléchargements en https ne suivent plus de redirection vers http.
- CI : actions GitHub fixées à un commit, mises à jour proposées par Dependabot, analyse CodeQL.
- Migration `init-0.0.44.sql` : colonnes `role_key_hint`, `role_key_expires`, `role_totp_*` de `obs_roles`, table
  `obs_resolutions_history`. Revenir à une version antérieure demande de restaurer la sauvegarde de la base (les
  versions précédentes ne reconnaissent pas les empreintes des clés).

## 0.0.43

### Type d'usager et date de fin dans l'éditeur web (#382, #383)
- **`get_usertypes.php`** expose désormais un indicateur **`utdefault`** sur le type d'usager configuré par défaut
  (page « Types d'usager » de l'admin), quand il est actif. L'application web s'en sert pour **pré-cocher** ce type à
  la création d'une observation.
- **`get_categories.php`** expose, par catégorie ayant une date de fin estimée par défaut, les champs
  **`catenddatemode`** (`obs` ou `pub`) et **`catenddatedays`** (délai en jours). Ajout seulement : les catégories sans
  date par défaut ne portent pas ces champs. L'application web s'en sert pour pré-remplir et afficher ou masquer le
  champ « date de fin » de l'éditeur.
- **Admin, page « Catégories »** : le réglage de la date de fin estimée par défaut passe par un bouton **sur chaque
  ligne de catégorie** (la section dédiée est supprimée). Comportement et stockage inchangés.

### Types d'usager nationaux, sous-types et restriction par catégorie (#382)
- **Les types d'usager viennent désormais de la configuration partagée** (vigilo-conf, `usertypelist.json`), comme
  les catégories nationales. Chaque instance ne peut plus que les **désactiver / réactiver** (page « Types d'usager »
  de l'admin) ; la **création / le renommage** de types propres à l'instance est retiré. Les types propres créés avec
  0.0.42 (`ut_custom = 1`) **restent listés et désactivables**, mais ne peuvent plus être créés ni renommés.
- **Sous-types** : un type national peut porter des **sous-types** (ex. piéton → « en fauteuil roulant »,
  « aveugle ou malvoyant »…), multilingues, chacun désactivable par l'instance. `get_usertypes.php` les expose sous
  **`utsubtypes`** (`stid`, `stname`, `stname_en_US`, `stdisable`). Une observation peut porter, **pour chaque type
  choisi, un ou plusieurs sous-types** (`create_issue.php`, paramètre **`usersubtypes`** ; `get_issues.php`, champ
  **`usersubtypes`**). Un sous-type n'est conservé que si son type parent est choisi (sinon erreur
  **`USERSUBTYPENOTALLOWED`**). Les observations antérieures n'ont **aucun** sous-type.
- **Restriction des types par catégorie** : une catégorie peut limiter les types d'usager qui la concernent (vide =
  tous). Catégories nationales : champ **`catusertypes`** de `categorielist.json`, exposé par `get_categories.php`.
  Catégories propres à l'instance : réglage dans l'admin (bouton « Types d'usager » sur la ligne de catégorie).
  `create_issue.php` **refuse** un type hors de la contrainte (erreur **`USERTYPENOTALLOWED`**) et, si un seul type est
  permis, l'attribue d'office.
- **Compatibilité** : ajout de champs seulement ; les clients à jour affichent les sous-types et la restriction, les
  anciens les ignorent. Migration `init-0.0.43.sql` (tables `obs_observation_usersubtypes`, `obs_usersubtypes`,
  `obs_category_usertypes`). La liste nationale ne contient plus le type « PMR » (couvert par les sous-types de
  piéton) ; aucune observation existante n'est modifiée.

## 0.0.42

### Type d'usager des observations (#382)
- **Nouveau champ « type d'usager »** sur les observations : le profil de déplacement concerné par le problème
  (piéton, cycliste, PMR, VÉLI…). Une observation peut en porter **plusieurs** (choix multiple). Les types sont
  pré-amorcés avec quatre valeurs nationales (migration `init-0.0.42.sql`, table `obs_usertypes`) et chaque instance
  peut **ajouter / renommer / activer / désactiver / supprimer** les siens depuis la nouvelle page
  **« Types d'usager »** de l'admin (accès administrateur), en gardant **toujours au moins un type actif**.
- **API** : nouvelle route **`get_usertypes.php`** (liste des types de l'instance, lue par les applications, repli
  possible côté client si l'instance n'est pas à jour). `get_issues.php` expose un champ **`usertypes`** (tableau
  d'ids, vide pour les observations créées avant le champ) et accepte un **filtre `ut`** (ids séparés par des
  virgules). `create_issue.php` accepte le paramètre **`usertypes`** : saisie obligatoire quand plusieurs types sont
  actifs, attribution d'office quand un seul l'est. Les applications anciennes qui n'envoient pas le champ laissent
  l'observation sans type (migrables ensuite en lot), ou reçoivent le **type par défaut** si l'instance en a configuré
  un.
- **Admin** : affectation **en lot** des types d'usager (y compris aux observations anciennes sans type) et édition
  unitaire depuis la fiche d'une observation ; répartition par type d'usager dans les **rapports** et les
  **statistiques**.

### Date estimée de fin des observations (#383)
- **Nouveau champ optionnel « date de fin estimée »** par observation (`obs_list.obs_end_estimated`, horodatage unix,
  `0` = aucune), exposé par `get_issues.php` (champ **`end_estimated`**) et saisissable dans `create_issue.php`.
- **Valeur par défaut configurable par catégorie** (admin, page « Catégories ») : *aucune*, *délai depuis la date
  d'observation* ou *délai depuis la date de publication* (ex. +180 jours). Le mode « publication » est **matérialisé
  au moment de l'approbation** (`approve.php`, approbation depuis l'admin). Affectation / recalcul **en lot** et
  édition unitaire dans l'admin ; indicateur d'échéance (observations en retard) dans les rapports.

## 0.0.41

### Journal (administration)
- **Les actions de modération faites depuis l'application web sont désormais journalisées.** La
  publication / dépublication (`approve.php`) et la suppression par un modérateur (`delete.php`) se font
  par clé, sans session d'admin : elles n'apparaissaient donc pas dans le journal. Elles y figurent
  maintenant (`observation_approve` / `observation_delete`, `via: api`), avec le **login du modérateur**
  (ou son rôle quand le compte n'a qu'une clé). `audit_log()` accepte un acteur explicite
  (login / rôle) pour ces routes publiques. Une suppression par l'auteur lui-même (via `secretid`)
  n'est pas une action de modération et n'est pas journalisée.

### Comptes (administration)
- **Création d'un compte modérateur débloquée** : les champs *Login*, *Mot de passe* et *Envoyer un lien pour choisir
  le mot de passe* sont désormais réservés aux comptes **admin** et **citystaff** (ceux qui se connectent). Pour un
  **modérateur / invité** (clé seule) ils sont masqués dans le formulaire et ignorés à l'enregistrement : remplir un
  login, un mot de passe ou cocher la case ne bloque plus la création (`app/admin/inc/accounts.php`).
- **Clé « déjà utilisée »** : le message indique maintenant **quel compte** (#id, login ou rôle) détient déjà la clé,
  pour pouvoir la libérer ; un échec de la requête de vérification n'est plus confondu avec un doublon.

### Fréquentation (statistiques de visites)
- Affichage des graphiques corrigé : les libellés du graphique « Par type d'appel » (barres horizontales) étaient
  surdimensionnés et noirs, donc illisibles et invisibles en thème sombre (règle CSS `.label` présente dans
  `report.css` mais pas dans `admin.css`) ; la valeur au-dessus de la plus haute colonne était tronquée (marge haute
  ajoutée dans `report_svg_columns`, qui profite aussi aux graphiques des rapports).
- **Mise en page des graphiques sur mobile** : le SVG (texte en unités de `viewBox`) rapetissait jusqu'à l'illisible
  sur petit écran et grossissait sur grand écran. La largeur est désormais plafonnée et les graphiques défilent
  horizontalement quand la carte est plus étroite qu'eux (CSS `.problem-chart`), ce qui garde un texte lisible.

## 0.0.40

### Fréquentation (statistiques de visites)
- Nouvelle page **« Fréquentation »** dans le menu de l'admin (administrateurs) : nombre d'appels à l'API de
  l'instance, agrégés par jour — total, « chargements de l'appli » (`get_issues.php`), **visiteurs uniques par jour**
  (moyenne et maximum), graphiques par jour et répartition par type d'appel, avec un sélecteur de période (30 jours,
  90 jours, 1 an, tout).
- `includes/common.php` compte un appel par **route publique** dans une table dédiée `obs_api_stats`
  (migration `init-0.0.40.sql` : une ligne par route et par jour, incrémentée — pas de table par requête à purger).
  Les pages de l'admin, la CLI et les routes d'images (`get_photo.php`, `generate_panel.php`, un appel par vignette)
  ne sont pas comptées. Le comptage n'échoue jamais la réponse de l'API.
- Pour chaque appel compté, enregistre aussi une **empreinte quotidienne** de l'adresse IP du visiteur dans une table
  dédiée `obs_api_visitors` (même migration). L'empreinte est un HMAC (secret de l'instance, mêlé à la date) :
  **l'adresse IP n'est jamais stockée**, un même visiteur n'est compté qu'une fois par jour et une empreinte ne peut
  pas être recoupée d'un jour sur l'autre.

### Admin
- Les boutons **Panoramax** de la page Observations ouvrent désormais la vue Panoramax dans une **fenêtre**
  (iframe chargée à l'ouverture, déchargée à la fermeture pour arrêter la lecture), au lieu d'un nouvel onglet ;
  un lien « Ouvrir sur Panoramax » reste proposé dans la fenêtre.
- Journal : le filtre **« Login (vide) »** ne montre plus toutes les entrées mais bien seulement celles au login vide
  (actions publiques / système) ; un login vide était auparavant confondu avec « aucun filtre ».

## 0.0.39

### Bannières
La fonctionnalité bannière est entièrement disponible à partir de la 0.0.39 (`get_banner.php` renvoie la liste
`banners`) : la table `obs_banners` est arrivée en 0.0.38 mais l'affichage côté application requiert la 0.0.39.
- **Plusieurs bannières affichées en même temps** : `get_banner.php` renvoie `banners`, la liste de toutes les
  bannières actives (la plus récemment commencée d'abord). L'application peut ainsi afficher un bandeau **et** une
  fenêtre venant de **deux bannières différentes** (elle choisit une bannière par type d'affichage).
- Nouvelle option **« Persistante »** par bannière (colonne `banner_persistent`) : quand elle est cochée,
  l'application réaffiche la bannière à **chaque ouverture** même si la personne l'a fermée, et rouvre la fenêtre au
  lancement ; sinon (défaut), une bannière fermée **ne revient pas**, même après redémarrage, tant que son contenu
  n'a pas changé.
- Nouveau **titre** facultatif par bannière (colonne `banner_title`), affiché en gras au-dessus du message (remplace
  l'ancien libellé de type), configurable dans l'admin en plus du message.
- **Mise en forme** du message reconnue par l'application : `**gras**`, `_italique_` et liens
  `[texte](https://adresse)` (uniquement `http`/`https`), retours à la ligne conservés.
- Table `obs_banners` : colonnes `banner_title` et `banner_persistent` ajoutées (migration `init-0.0.39.sql`,
  rejouable).

## 0.0.38

### Corrections
- Statistiques (application, site) : nouveau paramètre `get_issues.php?resolvedhidden=1` qui conserve les observations
  résolues même au-delà de `vigilo_resolved_hide_days` (le filtre d'approbation est maintenu). Les statistiques
  comptent ainsi **toutes les observations publiées**, y compris les résolues anciennes, qui en étaient exclues.
- Qualité des adresses (admin) : deux écritures qui ne diffèrent que par une apostrophe (donc par le découpage des
  mots), par exemple « Boulevard de Lauriol » et « Boulevard de l'Auriol », ne sont plus regroupées comme une même rue
  et ne sont donc plus « corrigées » l'une vers l'autre (le regroupement orthographique garde apostrophes et traits
  d'union, et ne réunit que les variantes de casse, d'accents et d'espaces).

### Bannières (annonces) configurables
- Nouvelle page **« Bannière »** dans le menu de l'admin (table dédiée `obs_banners`, migration `init-0.0.38.sql`) :
  gérer **plusieurs bannières** affichées dans l'application web, chacune avec un **message**, un **type** (Information,
  Succès, Attention, Alerte — couleur et icône), une **plage début/fin** facultative (date et heure), un **affichage**
  (bandeau sous la barre du haut, fenêtre au lancement, ou les deux), les **scopes concernés** de l'instance (aucun =
  tous) et un interrupteur **activée**. On peut ainsi **programmer** des bannières dans le temps.
- Nouvelle route **`get_banner.php?scope=<scope>`** : renvoie `{"banner": {...}}` — la bannière active (activée, dans sa
  plage, ciblant ce scope ; la plus récemment commencée si plusieurs) — ou `{"banner": null}`. `id` est un condensé du
  contenu : modifier une bannière la ré-affiche (l'application la garde fermée par `id` jusqu'au prochain message).
  Ajout seulement, repli : aucune bannière (route en 404 sur une instance plus ancienne).

### Observations non modérées : affichage public configurable
- Nouveau réglage **« Observations non modérées »** (`vigilo_shownonapproved`, page Réglages de l'admin) : choisir ce
  que le public voit d'une observation en attente — **ne rien afficher** (`0`), **photo pixelisée** (`pixelated`,
  comportement historique) ou **image de substitution** (`substitute`, l'image générique `style/image_404.jpg` à la
  place de la photo). L'ancienne valeur `1` est lue comme `pixelated` (compatibilité).
- Nouveau réglage **« Masquer le texte des observations non modérées »** (`vigilo_shownonapproved_notext`, case à
  cocher) : quand il est actif, `get_issues.php` renvoie un commentaire et une explication vides pour les observations
  non modérées du public (le modérateur et l'auteur gardent le texte).
- Replis : réglages absents → comportement historique (photo pixelisée, texte visible) ; `generate_panel.php` sert
  l'image de substitution en mode `substitute` (repli sur la pixelisation si le fichier manque), le cache distingue
  chaque mode.

### Image Docker
- **PHP 8.5** (`php:8.5-apache-trixie`, Debian 13) au lieu de PHP 8.3 (Debian 12). Le code reste compatible
  PHP 7.3 à 8.5 : `curl_close()`, sans effet depuis PHP 8.0 et dépréciée en 8.5, n'est plus appelée qu'en PHP 7.
  La CI vérifie la syntaxe sous 7.3, 8.3 et 8.5 et refuse une syntaxe dépréciée. Contrat de l'API, smoke de l'admin et
  tests fonctionnels passent sous PHP 8.5 sans aucun message PHP (dépréciation, avertissement, notice) : le seul relevé,
  `create_issue.php` sans `version` (`null` passé à `mysqli_real_escape_string()`, déprécié depuis PHP 8.1), est corrigé.

### Problèmes
- Un problème créé depuis une **suggestion filtrée** garde ses filtres jusqu'au rattachement des observations :
  observations archivées ou résolues comprises et ville (liens « Créer le problème » : `archived=1`, `resolved=1`,
  `city=<id>`), rappelés sous la carte du formulaire. La fenêtre ouverte après la création compte les observations
  avec ces filtres (cases cochées, nouvelle case « Seulement à <ville> »), et la carte de la fiche montre les
  observations à rattacher ainsi comptées.

## 0.0.37

### Problèmes
- Suggestions : filtre **Regroupement** — par zone (rayon) ou même rue (comme avant), par zone seulement, ou **par rue**
  (même rue de la même ville, quelle que soit la distance) ; une suggestion par rue crée un problème à zone de rues,
  ses rues proposées.

### Problèmes : notes de suivi et jalons
- Une note de suivi d'un problème est **privée** par défaut (case « Note privée », comme avant : seulement dans
  l'admin). Une note non privée figure dans le rapport du problème (section « Suivi du problème ») et peut marquer un
  **jalon** (visite terrain, rendez-vous en mairie…) avec sa date : les jalons sont numérotés sur la **frise
  chronologique** de la fiche, du rapport du problème et du détail des problèmes du rapport, avec leur légende. La
  visibilité et le jalon d'une note existante se modifient depuis la fenêtre des notes.
- Carte du formulaire d'un problème (création, modification) : les **autres problèmes** y sont affichés en gris
  (pointillés pour un problème résolu ou clos, titre, statut et nombre d'observations au survol), sous la zone tracée ;
  un clic sur leur zone place quand même le centre ou un point ; case « Autres problèmes » pour les masquer.
- Les **observations résolues** (dans une résolution « Résolue ») ne sont plus proposées pour les nouveaux problèmes :
  ni dans les suggestions (filtre « Observations résolues », non par défaut), ni au comptage et au rattachement des
  observations existantes (case « Inclure les observations résolues », décochée par défaut ; une observation déjà
  rattachée au problème reste comptée), ni au rattachement automatique à la publication.
- Migration `init-0.0.37.sql` : colonnes `note_private` (1 par défaut : les notes existantes restent privées),
  `note_milestone` et `note_milestone_time` de `obs_notes`.

### Rapports
- Les références aux observations (jeton, par exemple `431CA5EB`) sont des liens vers l'observation dans l'application
  web (lieux récurrents, détail des problèmes, rapport d'un problème), comme la variable `{{observation_url}}` des
  webhooks.
- Commentaires des observations d'un problème : « Quelques commentaires » dans le détail de chaque problème du rapport et
  section « Ce que disent les observations » dans le rapport d'un problème (les plus récents, chacun une fois).

### Adresses des observations
- Corrections des adresses : les caractères invisibles de l'adresse d'origine sont montrés (␣ espace en trop, ⍽ espace
  insécable) et une correction « Mise en forme » précise ce qu'elle change (espaces en double, espace au début ou à la
  fin, espace insécable, virgules, apostrophe), pour les corrections dont l'avant et l'après s'affichaient pareil. Deux
  villes de même nom sont distinguées par leur numéro.
- **Type de voie uniformisé** : le premier mot de la rue est écrit en toutes lettres avec une majuscule (« rue » →
  « Rue », « Bd » → « Boulevard », « av. » → « Avenue », « rte » → « Route », « imp » → « Impasse »…), à la création
  d'une observation et dans les corrections proposées (raison « Type de voie uniformisé »). Les rues sont aussi
  comparées ainsi (« Bd X » = « Boulevard X ») : zones de rues des problèmes, rues des rapports, suggestions, rues
  surlignées.
- Liens « Afficher » des observations sans ville ou dans une ville non référencée : archivées comprises, et la liste
  s'ouvre sur le premier onglet qui a des observations (elle pouvait paraître vide).

## 0.0.36

### Problèmes et rapports
- **Suggestions de problèmes** : l'adresse est suivie de la ville ; filtres de recherche (ville, catégorie, observations
  archivées — exclues par défaut —, période, nombre minimal d'observations, rayon), avec pour valeurs par défaut les
  réglages de la page Configuration ; « Ignorer » garde les filtres.
- **Rapport** : la section « Lieux récurrents » vient après les problèmes et, quand le rapport contient les problèmes,
  ne reprend plus les lieux déjà suivis par un problème (leur nombre est indiqué).
- **Photos des rapports** (lieux récurrents, détail des problèmes, rapport d'un problème) : les plus récentes parmi
  celles qui existent ; l'image « Photo non disponible » seulement quand aucune observation n'a de photo.

### Adresses des observations
- **Qualité des adresses** (page Observations, administrateurs) : remplace l'alerte « Observations sans villes
  configurées » et son import sans aperçu. Les corrections proposées s'affichent avant / après avec leur raison, cochées
  par défaut, et ne sont appliquées qu'après « Appliquer » (journal `observation_address_fix`) : ville reconnue dans
  l'adresse (sans tenir compte des majuscules, des accents, de « St » / « Saint », ou par son code postal), ville non
  référencée qui correspond à une ville de l'instance, ville extraite de l'adresse, ville en double retirée,
  **numéro de bâtiment retiré**, code postal, pays et espaces retirés, **même rue écrite différemment dans la même
  ville** ramenée à son orthographe la plus fréquente. Filtre par raison ; les observations restant sans ville
  référencée sont comptées avec un lien vers leur liste.
- **À la création d'une observation** (`create_issue.php`, sans `cityid`) : même nettoyage de l'adresse (sans numéro de
  bâtiment, code postal ni pays) et même reconnaissance de la ville. La réponse de l'API ne change pas.

### Observations
- **Liste compacte** : une ligne par observation (miniature, token, date, catégorie, commentaire, adresse) au lieu
  d'un formulaire complet ; **Modifier** ouvre une fenêtre (commentaire, explication, catégorie, rue, ville, date,
  heure) ; Archiver, Effacer le cache, Remettre à qualifier et Supprimer passent dans un menu « … » ; les notes se
  déplient sous l'observation. Sur mobile, la photo est à gauche des textes.
- **Ajouter à une résolution** : bouton « Résolution » sur chaque observation approuvée hors résolution, qui ouvre une
  fenêtre pour l'ajouter à une résolution existante (liste groupée par statut avec token, commentaire et nombre
  d'observations, **filtrable en tapant un token**) ou en créer une nouvelle. Le même filtre est proposé dans l'action
  groupée « Ajouter à une résolution existante ».
- Lien **Panoramax** sur chaque observation (photos de rue autour de son emplacement, explore.panoramax.fr).
- Pagination condensée (« … ») quand les pages sont nombreuses.
- Page Observations : seuls les boutons utiles sont affichés. Pas de « Approuver » pour une observation approuvée, pas
  de « Désapprouver » pour une observation refusée, « Nouvelle résolution » pour les seules observations approuvées.
  Les actions groupées suivent l'onglet (modération, résolutions) et le filtre d'archives (« Archiver » ou
  « Désarchiver »).

### Résolutions
- **Liste compacte** : 25 résolutions par page, une ligne chacune ; les observations s'affichent en pastilles (retrait
  par « × », les 12 premières puis « + n » à déplier, ajout par token) ; boutons d'état plus courts ; commentaire et
  date modifiables dans une fenêtre.
- **Recherche** par token de la résolution, commentaire ou token d'une de ses observations (les badges de résolution
  de la page Observations y mènent).

### Noms de rues
- Partout où l'admin utilise les rues des observations, une même rue est reconnue quelle que soit son écriture :
  casse, accents, espaces et numéro (« avenue de lodève » = « Avenue De lodève » = « Avenue de lodeve » =
  « 5 avenue de lodeve »). Concerné : rues les plus concernées et lieux récurrents du rapport, rues et points chauds du
  rapport d'un problème, rues proposées dans le formulaire d'un problème, suggestions de problèmes, zone de rues.
  La rue est affichée sous son orthographe la plus fréquente. L'API publique ne change pas.

### Problèmes
- Formulaire d'un problème : **aucune catégorie cochée = toutes les catégories**, comme pour les filtres des webhooks
  et des rapports (« Toutes les catégories » affiché dans la liste, la fiche, les rapports et la variable
  `{{problem_categories}}` des webhooks ; un tel problème apparaît avec le filtre de n'importe quelle catégorie ; une
  fusion avec un problème sans catégorie donne un problème sur toutes les catégories).
- Après l'enregistrement d'un problème (création ou modification), sa **fiche** s'affiche au lieu de la liste
  (« Annuler » y revient aussi). Sur la fiche, les actions ramènent à leur cadre avec leur message : **Compter** et
  **Rattacher** au cadre « Rattachement des observations existantes », rattachement par token, **Détacher** et
  **Séparer** au cadre des observations rattachées.
- Formulaire d'un problème (création, suggestion, modification) : au survol d'une observation de la carte, l'infobulle
  affiche aussi sa **photo** et sa **date** (en plus du token et de l'adresse).
- Onglet **Carte** de la page Problèmes : **une couleur par problème** (au lieu d'une couleur par statut), légende
  listant les problèmes avec leur couleur, leur statut et un lien vers leur fiche ; problème résolu ou clos en
  pointillés.

## 0.0.35

### Problèmes
- Liste des problèmes : seuls les problèmes **actifs** (ouvert, en cours, en attente) sont affichés par défaut ;
  statut « Tous » pour les voir tous (`status=all`).
- Onglet **Carte** : un problème de rues est représenté par ses **rues surlignées** seules (ses observations seulement
  si aucune rue n'est trouvée), même sans observation rattachée (rues cherchées dans leur ville). Correction : la carte
  ne s'affichait pas quand elle contenait à la fois des cercles et des problèmes de rues.
- Bouton **Diffuser** grisé tant qu'aucun webhook actif ne suit l'événement « Diffusion d'un problème » ; une
  diffusion sans webhook est refusée et ne change plus le statut du problème.
- Les réponses d'Overpass (rues surlignées) sont gardées dans le navigateur (7 jours, 1 jour quand aucune rue n'est
  trouvée ; jamais les échecs) pour ne pas l'interroger à chaque affichage.

### Rapport d'un problème
- Bouton **Rapport** sur la fiche d'un problème : rapport imprimable (« Imprimer / PDF »), en document A4 ou en
  diaporama, avec une **analyse** de ses observations :
  - synthèse : chiffres clés et constats rédigés ;
  - **temporalité** : période, rythme (moyenne par mois, intervalle médian, plus longue période sans observation),
    tendance des 3 derniers mois, mois le plus chargé, frise, évolution par mois (par année au-delà de 3 ans), matrice
    jours × heures, part des jours de semaine, moments de la journée ;
  - **répartition géographique** : carte (zone, observations, rues surlignées), dispersion autour du centre (médiane,
    90 %, étendue), rues et villes concernées, points chauds, observations hors de la zone ;
  - types, état de traitement et délai de résolution, dernières photos ; jamais les notes internes.
  Comptes citystaff : problèmes ayant des observations dans leurs villes, et ces observations seulement.
- Rapports imprimés : les cartes des problèmes sont recentrées à leur largeur imprimée.

### Rapport pour une collectivité
- **Problèmes à inclure** selon leur statut (cases « Ouvert », « En cours »… ; aucune cochée : tous), pour le tableau et
  le détail des problèmes (paramètre `problem_status[]`).
- Photo absente : image par défaut « Photo non disponible » (lieux récurrents, détail des problèmes), aussi à
  l'impression.
- Cartes du rapport : les points sont **plus petits quand ils se chevauchent** (nombreux lieux proches au zoom
  affiché), recalculés à chaque zoom, à l'impression et en présentation.

## 0.0.34

### Problèmes
- Rattachement des observations existantes (**Compter** / **Rattacher**) : les observations **archivées** ne sont
  prises en compte que si la case « Inclure les observations archivées » est cochée (décochée par défaut).
- Fiche d'un problème : **frise chronologique** compacte et horizontale (une case par mois, par trimestre au-delà de
  4 ans, par année au-delà de 12 ans, d'autant plus foncée que les observations y sont nombreuses) et **matrice jours ×
  heures** (une case par
  jour et par heure, d'autant plus foncée que les observations y sont nombreuses, comme les statistiques de
  l'application web) ; **pagination** des observations rattachées (20 par page).
- Problèmes de **rues** : les rues sont **surlignées** sur les cartes (fiche, formulaire, onglet Carte, détail du
  rapport), d'après OpenStreetMap (API Overpass, depuis le navigateur) : voies du même nom (sans tenir compte des
  majuscules, des accents ni de la ponctuation) autour des observations du problème, ou dans la ville de la rue. Sans
  réponse d'Overpass, seules les observations sont affichées.
- Onglet **Carte** de la page Problèmes : zones des problèmes (filtres de la liste), couleur du statut, lien vers leur
  fiche ; un problème de rues est représenté par ses observations.
- Bouton **Diffuser** sur chaque problème de la liste : appelle les webhooks du nouvel événement `problem.broadcast`
  (« Diffusion d'un problème », variables `problem_*`) et passe le problème « En attente » (journal
  `problem_broadcast`).
- Page **Observations** : une observation rattachée à un problème affiche un lien vers ce problème.
- **Séparer** un problème : sur sa fiche, les observations cochées (page affichée) sont déplacées vers un **nouveau
  problème** (copie : catégories, zone, période, priorité, statut ; zone à ajuster ensuite) ou vers un autre problème
  (journal `problem_split`).
- **Fusionner** deux problèmes : depuis la fiche, le problème passe dans le problème choisi (observations, notes,
  catégories réunies, période couvrant les deux ; zone du problème choisi conservée), puis est supprimé (journal
  `problem_merge`).
- Fiche d'un problème : les **notes de suivi** s'ouvrent dans une fenêtre, depuis le bouton « Notes » (avec leur
  nombre) de l'encart principal.
- **Création** d'un problème : une fenêtre s'ouvre aussitôt avec le comptage des observations existantes qui lui
  correspondent et propose de les rattacher (même cadre que sur la fiche).
- **Accueil** de l'admin : nombre de problèmes, avec la part des observations publiées rattachées à un problème et le
  nombre de problèmes actifs (limité à ses villes pour un citystaff).

### Webhooks
- Formulaire d'un webhook : le cadre **Variables** ne liste que les variables de l'événement choisi (celles des
  résolutions pour les événements de résolution, celles des problèmes pour la diffusion d'un problème) et précise de
  quelle observation viennent les variables de l'observation.

### Rapport pour une collectivité
- Formulaire : liste des **sections** à cocher (chiffres clés, évolution mensuelle, types, état de traitement, villes,
  rues, jours et heures, carte, lieux récurrents, problèmes suivis, détail de chaque problème, méthode) ; « Tout
  cocher » / « Tout décocher ». Les anciens liens (`problems=1`) restent valides.
- Nouvelle section **Détail de chaque problème** (administrateurs) : statut, priorité, date de création, catégories,
  zone, nombre et période des observations, description, **carte** (zone et observations du rapport), dernières
  **photos**, **frise chronologique** compacte, **matrice jours × heures** (deux diapositives en diaporama). Jamais
  les notes internes.
- Section « Jours et heures » : matrice jours × heures (à la place des deux histogrammes).
- Les libellés des cartes du rapport sont affichés comme du texte (plus de HTML interprété).

### Comptes : lien pour choisir son mot de passe
- Page **Comptes** : à la création (ou à la modification) d'un compte admin ou citystaff avec login, case « Envoyer un
  lien pour choisir le mot de passe » (le mot de passe peut alors rester vide), et bouton **Lien** sur chaque compte.
  Le lien (`admin/password.php?token=…`) est affiché une seule fois pour être transmis à la personne : à usage
  unique, valable 72 heures, remplacé par un nouveau lien ; seule l'empreinte SHA-256 du jeton est enregistrée.
  Journal : `account_password_link`, `account_password_set`.
- Migration 0.0.34 : table `obs_password_links`.

## 0.0.33


### Problèmes : résolution des observations
- Quand un problème passe à **Résolu**, sa fiche propose de passer ses observations publiées en **résolues** (après
  confirmation) : celles qui ne sont dans aucune résolution sont regroupées dans une nouvelle résolution « Résolue »
  datée du jour (commentaire « Problème résolu : <titre> »), les résolutions qui contiennent les autres passent à
  « Résolue » (datées du jour si elles n'avaient pas de date). La fiche signale les observations hors du problème
  présentes dans ces résolutions. Journal (`resolution_create`, `resolution_status`, `problem_resolve_observations`) et
  webhooks des résolutions comme depuis les pages Observations et Résolutions. Pas de migration.


### Problèmes : zone de rues, édition de la zone
- Nouvelle zone **Rues** (en alternative au cercle et au polygone) : une ou plusieurs rues (« Rue, Ville », ville
  facultative) comparées à l'adresse des observations, sans tenir compte des majuscules, des accents ni du numéro ; la
  ville est celle de l'adresse ou de l'observation. Le formulaire propose les rues des observations publiées ; un clic
  sur une observation de la carte ajoute sa rue. Le rattachement (rétroactif, automatique, à arbitrer) suit la même
  règle.
- Polygone : les points se **déplacent** (glisser), un point s'**insère** depuis le milieu d'un côté (clic ou glisser)
  et se **retire** par un clic droit (appui long) ; le polygone d'un problème existant se modifie ainsi depuis
  « Modifier » ou le lien « Modifier la zone » de sa fiche.
- La carte du formulaire affiche les **observations de la suggestion** (problème créé depuis une suggestion) ou celles
  **rattachées** au problème modifié ; les rues de la suggestion sont proposées pour la zone Rues.
- Migration 0.0.33 : colonne `obs_problems.problem_streets`. Rien ne change pour l'API publique.

## 0.0.32

### Problèmes (lot 1, première partie)
- Nouvelle page **Problèmes** dans l'admin (gérée par les administrateurs, issue #327) : un problème regroupe les
  observations publiées d'une **zone** (cercle ou polygone tracé sur la carte), d'une ou plusieurs **catégories** (les
  catégories nationales et celles de l'instance) et d'une **période** (début, fin facultative, sur la date des
  observations), avec une **priorité** (basse, normale, haute, critique) et un **statut** (ouvert, en cours, en
  attente, résolu, clos).
- Liste avec recherche (titre, description) et filtres (statut, priorité, catégorie), création, modification et
  suppression (les observations sont conservées). Les actions sont inscrites au journal (`problem_create`,
  `problem_edit` avec les valeurs modifiées, `problem_delete`).
- **Fiche d'un problème** : carte de la zone et des observations, rattachement des observations existantes en deux
  temps, **Compter** (aucune modification) puis **Rattacher** (avec confirmation, calcul refait, idempotent) ; une
  observation déjà dans un autre problème n'est jamais déplacée mais signalée (conflit, lien vers l'autre problème) ;
  rattachement manuel d'une observation publiée par son token, détachement. Journal : `problem_attach_retro`,
  `problem_attach`, `problem_detach`.
- **Rattachement automatique** à la publication d'une observation (admin, `approve.php`, ou photo reçue après
  l'approbation) au problème actif (ouvert, en cours, en attente) qui lui correspond, s'il n'y en a qu'un ; sinon
  l'observation apparaît dans le cadre **À arbitrer** de la page Problèmes. Journal : `problem_attach_auto`,
  `problem_attach_ambiguous`. Les réponses de l'API ne changent pas.
- Fiche d'un problème : changement du statut et de la priorité, **notes internes** (table `obs_notes`, colonne
  `note_problemid`), jamais publiées ni reprises dans les rapports. Le journal garde le texte d'une note supprimée
  (observation ou problème).
- **Suggestions de problèmes** (sur demande) : groupes d'observations publiées sans problème, de même catégorie et
  proches, selon des seuils réglables (page Configuration : nombre minimal, distance, période) ; « Créer le problème »
  ouvre le formulaire prérempli, « Ignorer » ne la propose plus (journal `problem_suggestion_dismiss`). Aucun problème
  n'est créé automatiquement.
- **Rapport pour une collectivité** : section « Problèmes suivis » (administrateurs, case du formulaire), avec l'état,
  la priorité et le nombre d'observations de chaque problème du rapport ; jamais les notes internes.
- Comptes **citystaff** : page Problèmes en **lecture seule**, limitée aux problèmes qui ont des observations dans
  leurs villes (et à ces observations), sans les notes internes ni aucune action.
- Migration 0.0.32 : tables `obs_problems` et `obs_problem_observations` (une observation dans un seul problème pour
  l'instant), colonne `obs_notes.note_problemid`,
  table `obs_problem_suggestions_dismissed`. Rien ne change pour l'API publique ni pour l'application web.

### Plus ancienne version prise en charge : 0.0.17
- Aucune instance en service n'est plus ancienne que la 0.0.17 (issue #328). Les migrations `init-0.0.2.sql` à
  `init-0.0.17.sql` sont remplacées par le schéma `schema-0.0.17.sql`, appliqué seulement à une base vide (même
  structure et mêmes réglages, vérifié par la CI). Une base plus ancienne que la 0.0.17 est refusée par la migration,
  sans être modifiée ; les procédures de mise à jour des versions antérieures (branches, 0.0.13) sont retirées de la
  documentation.
- La mise à jour depuis l'admin supprime les anciens fichiers de migration (`scripts/obsolete-paths.txt`).

### Webhooks : un événement par webhook
- Le formulaire des webhooks ne propose plus qu'**un seul événement** par webhook (boutons radio) : le corps et les
  variables dépendent de l'événement (une résolution n'a pas de commentaire d'observation, par exemple), et un
  webhook abonné à plusieurs événements envoyait des requêtes incomplètes ou invalides pour certains.
- Les webhooks créés avec plusieurs événements (0.0.24 à 0.0.31) continuent d'être envoyés ; ils sont signalés
  dans la liste, et leur modification demande de garder un seul événement (créer un webhook pour chacun des autres).

### Docker : Watchtower par défaut
- `docker-compose.yml` : le service `watchtower` (mise à jour depuis l'admin) est actif par défaut, sans profil ;
  `WATCHTOWER_TOKEN` est obligatoire dans `.env` et `VIGILO_WATCHTOWER_URL` vaut `http://watchtower:8080` par défaut.
- Le fichier fonctionne seul, sans copie du dépôt (la construction du serveur de floutage passe dans
  `docker-compose.dev.yml`) : la documentation d'installation donne directement le contenu de `docker-compose.yml`
  et `.env`.

## 0.0.31

### Assistant d'installation
- Premier accès à `/admin/` sur une instance non installée : **assistant d'installation** (`admin/setup.php`), le même
  en hébergement mutualisé et avec Docker, protégé par un **code d'installation** à usage unique écrit sur le serveur
  (`caches/setup-code.php`, affiché aussi dans les journaux du conteneur Docker) :
  - hébergement mutualisé : saisie de l'accès à la base, **test de la connexion et des droits** (création,
    modification, suppression d'une table), puis écriture de `config/config.php` (ou contenu à déposer par FTP) ;
  - Docker : vérification de la connexion (variables `MYSQL_*`) ;
  - création des tables avec les scripts de `migrations/`, comparaison de la version de la base et du code (refus
    d'une base plus récente) ;
  - compte administrateur (mot de passe de 10 caractères au moins), nom de l'instance, **URL de base et protocole
    détectés** d'après l'adresse utilisée ; l'assistant se ferme ensuite définitivement.
- Vérifications affichées : version de PHP, extensions, dossiers accessibles en écriture, base de données.
- L'ancien `install.php` (accessible à n'importe qui tant qu'aucun compte n'existait) est retiré ; s'il reste sur
  une instance, il est supprimé au démarrage du conteneur Docker, par l'accueil de l'admin et par la mise à jour depuis
  l'admin.

### Première configuration
- Accueil de l'admin : cadre **Première configuration** avec les étapes restantes (nom et adresse de l'instance,
  scope, villes, référencement dans vigilo-conf ; facultatif : modérateurs), leur avancement et un lien vers chaque
  page. Les badges « Étape N » du menu sont retirés.

### Instances de démonstration (écosystème fermé)
- Variables d'environnement (ou `config/config.php`) pour une instance qui ne dépend ni de vigilo-conf ni
  d'app.vigilo.city, utilisées par [vigilo-demo](https://github.com/jesuisundesdeux/vigilo-demo) :
  - `VIGILO_CONF_URL` : dossier de `citylist.json` et `categorielist.json` (vigilo-conf par défaut) ; liste des
    instances relue toutes les 5 minutes quand elle n'est pas celle de vigilo-conf ;
  - `VIGILO_WEBAPP_URL` : application web des liens des webhooks (`https://app.vigilo.city/` par défaut) ;
  - `VIGILO_SETUP_CODE` : code d'installation de l'assistant fixé par l'hébergeur (jamais affiché dans les journaux).
- Image Docker, `VIGILO_TRUSTED_PROXIES` : réseaux des proxys inverses devant le conteneur (Traefik, réseaux Docker),
  ajoutés à `mod_remoteip` : l'IP du client est lue dans `X-Forwarded-For`. Sans elle, derrière un proxy d'un autre
  réseau que `172.19.0.0/24`, tous les visiteurs partagent l'IP du proxy pour l'anti-spam et le blocage des connexions.

## 0.0.30

### Webhooks : filtres par catégorie et par ville
- Un webhook peut être limité à une ou plusieurs **catégories** et à une ou plusieurs **villes** (ou aux observations
  sans ville référencée) : cases à cocher du formulaire de la page Webhooks, aucune case cochée = toutes. Une
  résolution déclenche le webhook si l'une de ses observations correspond. Les filtres sont rappelés dans la liste
  des webhooks ; « Enregistrer et tester » indique quand l'observation de test est hors des filtres.
- Migration `init-0.0.30.sql` : colonnes `webhook_categories` et `webhook_cities` de `obs_webhooks` (vides : les
  webhooks existants restent inchangés).

### Clé modérateur fournie par la personne
- Page Comptes de l'admin : champ facultatif **Clé fournie par la personne**, pour enregistrer comme clé API du compte
  la clé qu'une personne a générée dans l'application web (« Devenir modérateur ») et transmise à l'association
  (20 à 64 lettres ou chiffres, unique). Sans clé fournie, la clé reste générée par l'instance.

### Correctifs
- Page Observations de l'admin : le cadre « Archiver par période » est placé sous la liste des observations ; le
  bouton « Archiver » / « Désarchiver » de chaque ligne et le badge « Archivée », illisibles en thème sombre, sont
  désormais visibles dans les deux thèmes.

## 0.0.29

### Rapport pour une collectivité
- Nouvelle page **Rapports** de l'admin (administrateurs et comptes citystaff, limités à leurs villes) : rapport des
  observations publiées d'une période, de villes et de types d'observation choisis, en **document** (A4) ou en
  **diaporama** (16:9, mode présentation), enregistrable en PDF par l'impression du navigateur.
- Chiffres clés (nombre, moyenne par mois, évolution par rapport à la période précédente, pour 10 000 habitants, taux
  de résolution et de prise en charge, délai médian de résolution, lieux et lieux récurrents), graphiques (mois, types,
  état de traitement, villes, rues, jours, heures), carte des lieux et **observations similaires regroupées** (même
  catégorie, à moins de 25 à 200 m ou dans la même rue) avec photo, dates et états.
- Sans nouvelle dépendance : graphiques en SVG générés en PHP, carte Leaflet déjà présente dans l'admin.

### Archivage des observations
- Page Observations de l'admin (administrateurs) : une observation peut être **archivée** (bouton « Archiver » de sa
  ligne, ou actions groupées « Archiver » / « Désarchiver » sur la sélection), et toutes les observations d'une
  **période** (date de l'observation), d'une catégorie ou de toutes, avec le cadre « Archiver par période » (aperçu du
  nombre d'observations, puis confirmation). Filtre « Archives » (non archivées par défaut, archivées, toutes) et
  badge « Archivée ». Actions journalisées (`observation_archive`, `observation_unarchive`,
  `observation_archive_period`).
- API : une observation archivée n'est plus listée par `get_issues.php` (application, carte, site) ; elle reste
  accessible par son `token` (liens) et comptée dans les statistiques : nouveau paramètre `archived=1` qui l'inclut,
  avec un nouveau champ `archived` (0 ou 1) sur chaque observation. Réponse inchangée sans ce paramètre.
- Migration `init-0.0.29.sql` : colonne `obs_list.obs_archived`.

## 0.0.28

### Scopes : site de l'association
- Nouveau champ « Site de l'association » sur la carte de chaque scope (page Scopes de l'admin) : adresse
  `http(s)://` du site de l'association qui gère le territoire. Renvoyé par `get_scope.php` dans le nouveau champ
  `association_url` (vide s'il n'est pas renseigné) et affiché sur la page du territoire sur vigilo.city.
- Migration `init-0.0.28.sql` : colonne `obs_scopes.scope_association_url`.

## 0.0.27

### Observations liées à plusieurs résolutions
- `get_issues.php` renvoyait une entrée par résolution : une observation résolue qui figurait aussi dans une
  résolution plus récente (envoyée depuis l'application, « indiquée résolue ») apparaissait en double et pouvait être
  affichée « en résolution ». Une seule entrée, avec le statut le plus avancé (résolue > indiquée résolue > en cours >
  prise en compte) ; le masquage des anciennes observations résolues (`vigilo_resolved_hide_days`) suit la même règle.
- Admin, page Observations : le badge « En résolution » affiche l'état réel (Résolue, Indiquée résolue, En cours de
  résolution, Prise en compte).

### Webhooks : description de l'action
- Variables `{{event_label}}` (nom de l'événement, comme dans l'admin) et `{{event_description}}` (l'action en une
  phrase : « Observation ABCD1234 publiée : Véhicule ou objet gênant, Rue de la Gare (Montpellier). », « Résolution
  R123 : En cours de résolution → Résolue (2 observations). »…), utiles pour un webhook abonné à plusieurs événements.
- Admin, « Enregistrer et tester » sans observation : `{{event_label}}` est rempli dans les valeurs d'exemple. Modèles
  « JSON générique » et « Slack / Mattermost » : `{{event_label}}` et `{{event_description}}`.

### Webhooks : photo pixelisée dans Slack après approbation
- `{{photo_url}}` porte un paramètre `v` (état de modération et date de la photo, ignoré par `generate_panel.php`) :
  le lien d'une observation approuvée diffère de celui de la photo pixelisée envoyé à sa création. Slack garde en cache
  les images par adresse et affichait encore la version pixelisée au message « Observation approuvée ».

## 0.0.26

### API
- `mosaic.php` (page HTML des photos en mosaïque, observations similaires) est supprimée, avec `style/mosaic.css` :
  l'application web (1.14.0) affiche elle-même les observations similaires dans la fiche d'une observation (mêmes
  règles : même catégorie, à moins de 300 m ou à la même adresse). La recherche « Similaires » de l'admin est inchangée.

### Webhooks : photo d'origine pour les modérateurs
- Variable `{{photo_full_url}}` : lien vers la photo d'origine (non pixelisée, même avant modération), signé et valable
  7 jours, par exemple pour l'afficher dans le canal des modérateurs avec l'événement « Nouvelle observation ».
  `get_photo.php` accepte ce lien signé (`exp`, `sig`) ; le secret de signature est créé automatiquement
  (`vigilo_photo_link_secret` dans `obs_config`, supprimer cette ligne invalide les liens envoyés).

## 0.0.25

### Administration
- Création d'une catégorie de l'instance : rappel qu'une catégorie utile à d'autres instances peut être proposée
  dans la liste nationale par une pull request sur vigilo-conf (`main/categorielist.json`).

### Webhooks
- `{{photo_url}}` pointe vers `generate_panel.php`, public dans tous les états (photo pixelisée tant que l'observation
  n'est pas approuvée) : `get_photo.php` refusait les photos non approuvées et Slack rejetait le message
  (`invalid_blocks`) pour une nouvelle observation. « Enregistrer et tester » utilise une observation dans l'état de
  l'événement (nouvelle, refusée).

## 0.0.24

### Docker
- Watchtower (mise à jour de l'image depuis l'admin) : image `nickfedor/watchtower`, version maintenue de
  `containrrr/watchtower`, archivée, qui ne démarre plus avec Docker Engine 29 (`client version 1.25 is too old`).
  Reprendre le `docker-compose.yml` (ou `WATCHTOWER_IMAGE=nickfedor/watchtower:1`), voir doc/UPGRADE.md.
- Le bouton de l'admin appelle l'API de Watchtower en POST (seule méthode acceptée par la nouvelle image).

### Webhooks
- Nouveaux événements (#198) : nouvelle observation (`observation.created`, à la réception de sa photo, par exemple pour
  prévenir les modérateurs, #239), observation refusée (`observation.disapproved`), nouvelle résolution
  (`resolution.created`) et changement d'état d'une résolution (`resolution.status_changed`), en plus de la publication.
  Un webhook peut s'abonner à plusieurs événements (cases à cocher ; les webhooks existants gardent la publication).
- Nouvelles variables : `approved` et, pour les résolutions, `resolution_token`, `resolution_status`,
  `resolution_status_name`, `resolution_previous_status`, `resolution_comment`, `resolution_date`,
  `resolution_photo_url`, `resolution_observations`. Le journal des envois indique l'événement.
- Migration `init-0.0.24.sql` : colonne `webhook_event` élargie (liste d'événements).

### Administration
- Suppression d'une catégorie de l'instance utilisée par des observations : les observations sont déplacées vers une
  autre catégorie active ou supprimées (avec leurs photos), au choix, dans la fenêtre de suppression.
- Actions groupées sur les observations (approuver, désapprouver, remettre à qualifier, changer la catégorie ou la
  ville, nouvelle résolution regroupant la sélection, ajout à une résolution, effacer le cache, supprimer) et sur les
  résolutions (changer l'état, supprimer) : cocher les éléments puis choisir l'action. Mêmes droits que les actions
  unitaires (un citystaff seulement sur ses villes) ; les transitions d'état des résolutions sont contrôlées.

### Floutage des photos
- Serveur de floutage (`blur-server/`) plus fiable : détection des visages et des plaques par le modèle YOLO11s
  entraîné par Panoramax pour son service de floutage (SGBlur), exécuté sur CPU avec ONNX Runtime, complété par
  YuNet pour les visages proches. Les plaques lointaines sont trouvées et les textes et panneaux ne sont plus floutés
  à tort (98 à 100 % des plaques trouvées sur le benchmark OpenALPR). Environ 0,4 s par photo sur 4 cœurs.
- Nouveaux réglages : `BLUR_SIZES` (passe supplémentaire à 2048 pour les très petits visages), `BLUR_THREADS`,
  `BLUR_FACE_CONFIDENCE`, `BLUR_PLATE_CONFIDENCE`, `BLUR_MODEL`. Mettre à jour l'image `vigilo-blur`.

## 0.0.23

L'API reste compatible avec les applications ; la base est mise à jour automatiquement (migration
`init-0.0.23.sql` : table `obs_categories`, deux colonnes de `obs_webhooks`).

### Catégories
- Page « Catégories » de l'admin : désactiver des catégories nationales pour l'instance, ajouter des catégories propres
  à l'instance (numéros à partir de 1000 ; nom, nom anglais, couleur, résolvable).
- `get_categories.php` : catégories de l'instance au format de `categorielist.json` ; l'application web et le site
  l'utilisent et se rabattent sur la liste nationale pour les instances antérieures.

### Webhooks
- Correspondance des catégories par webhook : code de chaque catégorie dans l'outil appelé (`{{categorie_code}}`, par
  exemple le `service_code` Open311), et option pour n'envoyer que les catégories qui ont un code.

### Scopes et villes
- Page Scopes : carte (OpenStreetMap, Leaflet servi localement) pour tracer le rectangle du territoire, choisir le
  centre et le zoom des cartes (vue de la carte ou marqueur déplaçable) et rechercher un lieu.
- Identifiant de scope vérifié : `XX_nom` où `XX` est un numéro de département (01 à 95, 2A, 2B, 971 à 976) ou un code
  pays, et `nom` sans espace ni caractère spécial ; le département se remplit à partir de l'identifiant.
- Page Villes : import des communes françaises du territoire d'un scope (geo.api.gouv.fr : nom, code postal, surface,
  population), avec carte, sélection et doublons ignorés.

### Admin
- Villes, comptes et catégories de l'instance : listes en lecture, création et modification dans une fenêtre ; scopes :
  création dans une fenêtre, puis modification sur la carte de chaque scope (plus d'entrée vide à compléter). Les
  valeurs refusées rouvrent la fenêtre avec la saisie.
- Tableaux sans défilement horizontal : colonnes secondaires masquées sur les écrans étroits, observations et listes
  affichées en blocs sur tablette et mobile.
- Photos ouvertes dans une fenêtre plutôt qu'un nouvel onglet ; image par défaut si la photo manque.
- Cartes OpenStreetMap de l'admin : tuiles demandées avec l'origine du site (« Access blocked » corrigé).
- Champ « Texte de partage par défaut » retiré (il servait à Twitter) ; `tweet_content` reste renvoyé par `get_scope.php`.

### API
- `get_photo.php` et `generate_panel.php` répondent 404 (`PHOTONOTFOUND`) quand l'observation n'a pas de photo ; les
  applications affichent une image par défaut.

## 0.0.22

Version de sécurité et de maintenance. L'API reste compatible avec les applications : les réponses de
toutes les routes publiques sont vérifiées identiques à la 0.0.21 (tests de contrat, PHP 7.3 et 8.3), sauf
l'image renvoyée par `generate_panel.php` (voir « Fonctionnalités retirées »).

### Fonctionnalités retirées
- **Twitter** : publication automatique ou depuis l'admin, comptes Twitter (supprimés de la base, ils
  contenaient des secrets d'API), modèles de tweets, bibliothèque codebird.
- **Panneaux** : `generate_panel.php` ne génère plus d'image composée (photo, carte, textes). La route est
  conservée pour la compatibilité et renvoie la photo de l'observation, pixelisée tant qu'elle n'est pas
  approuvée, avec les mêmes paramètres (`token`, `s`, `secretid`, `key`) et les mêmes erreurs.
- **MapQuest** : plus de carte ni de clé d'API (#278 : plus besoin de compte MapQuest).
- Le champ `twitter` de `get_scope.php` est toujours renvoyé (valeur existante) mais n'est plus modifiable.

### Sécurité
- Injections SQL corrigées (`mosaic.php` sans authentification, commentaires tronqués après échappement,
  formulaires de l'admin, import des villes).
- XSS de l'admin corrigés, jeton CSRF sur toutes les actions de l'admin.
- Contrôle d'accès de l'admin, sessions durcies, limitation des tentatives de connexion,
  anciens mots de passe SHA-256 re-hachés automatiquement.
- Floutage appliqué à toutes les tailles d'image et renforcé ; plus d'image non floutée en cache.
- `install.php` ne peut plus créer d'administrateur sur une instance installée.
- Photo d'une observation approuvée non remplaçable ; upload validé avant écriture.
- Limitation des créations par IP (anti-spam, #139).
- Comptes citystaff limités à leurs villes (#240).
- Journal des actions privilégiées (#75) et vérifications de sécurité dans l'admin.

### Mises à jour
- Version unique (`app/includes/version.php`), migrations automatiques et rejouables, refus du retour arrière.
- Mise à jour depuis l'admin : archive signée, sauvegarde, migrations, retour arrière automatique.
- Docker : image PHP 8.3 publiée par la CI avec des tags glissants, mise à jour depuis l'admin avec Watchtower.

### Admin
- Interface modernisée (Bootstrap 5, thème sombre, responsive), sans ressource externe.
- Tableau de bord, notes privées des modérateurs (#266), gestion des villes des comptes citystaff (#237, #270),
  réglages regroupés.
- Les modérateurs voient les photos non pixelisées dans l'admin (`admin/photo.php`, réservé aux sessions admin).

### Floutage des photos
- Serveur de floutage optionnel (`blur-server/`, service `blur` du docker-compose, image
  `ghcr.io/jesuisundesdeux/vigilo-blur`) : visages et plaques d'immatriculation masqués sur chaque photo
  envoyée (observations et résolutions), sur CPU, sans service externe.
- Remplace l'appel spécifique à SGBlur : réglage générique « Serveur de floutage » (ancienne URL reprise)
  ou variable `VIGILO_BLUR_URL` ; tout serveur compatible (dont SGBlur) reste utilisable.
- Si le serveur échoue, la photo est enregistrée telle qu'envoyée (journalisé, en-tête `X-Vigilo-Blur: failed`) :
  la modération manuelle reste le garde-fou, l'envoi n'échoue jamais à cause du floutage.

### Webhooks
- Page « Webhooks » de l'admin : à chaque publication d'une observation (validation par un modérateur, depuis
  l'admin ou `approve.php`), appel d'un ou plusieurs endpoints HTTP (POST, PUT, PATCH ou GET).
- URL, en-têtes et corps personnalisables avec des variables (`{{token}}`, `{{comment}}`, `{{photo_url}}`,
  `{{observation_url}}`, `{{lat}}`…) échappées selon le format (JSON, formulaire, texte).
- Menu « Modèle » qui préremplit le formulaire : Mastodon, Slack / Mattermost, Discord, Bluesky (relais), ticketing de
  collectivité (Open311), Redmine, JSON générique ou vide (exemples détaillés dans `doc/WEBHOOKS.md`).
- Appels en parallèle après la réponse à l'application (5 s au plus, `VIGILO_WEBHOOK_TIMEOUT`), journal des envois,
  bouton de test ; un endpoint en échec n'empêche jamais la publication.

### Fonctionnalités et corrections
- Option pour masquer les observations résolues depuis N jours (#257).
- Image en base64 dans un corps JSON (#267), documentation de l'envoi d'image.
- Compatibilité PHP 8.x (#285), code toujours compatible PHP 7.3.
- `delete.php` sans notice PHP dans le JSON.
- Docker : volumes `images/` et `caches/` accessibles en écriture à Apache sur une installation neuve.
- Catégories et liste des instances mises en cache (plus de 500 si GitHub ne répond pas).
- `mosaic.php` sans scripts tiers.
