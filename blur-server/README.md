# Serveur de floutage Vigilo

Service optionnel qui masque les **visages** et les **plaques d'immatriculation** des photos
avant leur publication. Quand il est configuré, le backend lui envoie chaque photo reçue
(observations et résolutions) et enregistre la photo floutée à la place de l'originale.
Si le serveur ne répond pas ou renvoie une erreur, la photo est enregistrée telle
qu'envoyée et l'incident est journalisé (log PHP) : la modération manuelle reste le garde-fou,
une photo non approuvée n'étant visible que pixelisée.

Le service tourne sur le CPU, sans GPU ni accès réseau, avec la même méthode que le service de
floutage de [Panoramax](https://panoramax.fr) ([SGBlur](https://github.com/cquest/sgblur)) :

- visages et plaques : le modèle de détection **YOLO11s entraîné par Panoramax** sur des photos de
  rue (`models/yolo11s_panoramax.onnx`, classes panneau / plaque / visage), exécuté avec
  ONNX Runtime ; les panneaux de signalisation détectés ne sont **pas** masqués. La photo est
  analysée à **trois tailles** (416, 640 et 1024 px) : les petites trouvent les plaques et visages en
  gros plan, la grande ceux qui sont éloignés ;
- visages, en complément : le détecteur YuNet (OpenCV, `models/face_detection_yunet_2023mar.onnx`),
  meilleur sur les visages proches et de face, appliqué à la photo agrandie à 1600 px ;
- les zones détectées sont pixelisées puis floutées : l'opération est irréversible.

Temps de traitement : environ 0,5 s par photo (1024 px) avec 2 cœurs, 0,8 s avec un seul ;
mémoire : environ 400 Mo au repos, 650 Mo pendant le traitement de deux photos.

### Fiabilité

Mesurée sur 870 photos annotées d'[Open Images](https://storage.googleapis.com/openimages/web/index.html)
(1024 px, véhicules, vélos et rues du monde entier : 674 visages, 550 plaques, dont des plaques étrangères
carrées, floues, coupées ou très petites) et 153 photos de panneaux :

| | 0.0.44 | 0.0.45 |
|---|---|---|
| Visages masqués | 85 % | 91 % |
| Plaques masquées | 59 % | 74 % |
| dont plaques de 50 px de large ou plus | 65 % | 81 % |
| Zones masquées sans annotation correspondante | 0,8 par photo | 1,5 par photo |
| Surface de ces zones | 0,3 % de la photo | 1 % de la photo |
| Panneaux masqués (à plus de 30 %) | 0 sur 259 | 6 sur 259 |

Beaucoup des zones sans annotation sont de vrais visages (ou têtes de dos) et de vraies plaques absents des
annotations. **Aucun réglage ne trouve tout** : la modération reste nécessaire, surtout pour les plaques de
moins de 20 px de large, coupées ou très inclinées.

## Avec docker-compose

```sh
# .env
VIGILO_BLUR_URL=http://blur:8000/blur

docker compose --profile blur up -d
```

L'image `ghcr.io/jesuisundesdeux/vigilo-blur` est publiée à chaque version. Elle peut aussi être
construite depuis ce répertoire (`docker compose -f docker-compose.yml -f docker-compose.dev.yml --profile blur build blur`).

## Installation classique (hors Docker)

```sh
docker run -d --restart always -p 127.0.0.1:8000:8000 ghcr.io/jesuisundesdeux/vigilo-blur:0.0
# ou : pip install -r requirements.txt && python3 blur_server.py
```

puis, dans l'admin (Configuration > Photos), **Serveur de floutage** : `http://127.0.0.1:8000/blur`.

Le réglage de l'admin est prioritaire ; s'il est vide, la variable d'environnement
`VIGILO_BLUR_URL` du backend est utilisée ; si les deux sont vides, les photos sont publiées
telles qu'envoyées. Tout serveur répondant au même appel convient (par exemple
[SGBlur](https://github.com/cquest/sgblur), dont l'ancien réglage `sgblur_url` est repris
automatiquement en 0.0.22).

## API

| Appel | Réponse |
|---|---|
| `POST /blur`, photo dans le champ multipart `picture` (ou en corps brut `image/jpeg`, `image/png`…) | `200` `image/jpeg` : la photo floutée ; en-têtes `X-Blur-Faces` et `X-Blur-Plates` (nombre de zones masquées) |
| | `400` : pas une image ; `413` : photo trop grande |
| `GET /health` | `200` `{"status": "ok", "model": "yolo11s_panoramax.onnx", "sizes": [416, 640, 1024]}` |

```sh
curl -F picture=@photo.jpg http://127.0.0.1:8000/blur -o floutee.jpg
```

## Réglages (variables d'environnement)

| Variable | Défaut | |
|---|---|---|
| `BLUR_PORT` | `8000` | port d'écoute |
| `BLUR_WORKERS` | `2` | photos traitées en même temps |
| `BLUR_THREADS` | nombre de CPU / `BLUR_WORKERS` | threads de calcul par photo |
| `BLUR_SIZES` | `416,640,1024` | passes de détection (taille de l'image en pixels) ; `1024` seul est plus rapide mais manque davantage de plaques |
| `BLUR_FACE_CONFIDENCE` | `0.1` | score minimal d'un visage pour le modèle (plus bas : plus de visages trouvés) |
| `BLUR_PLATE_CONFIDENCE` | `0.15` | score minimal d'une plaque pour le modèle ; à augmenter si trop de zones sont masquées à tort |
| `BLUR_FACE_THRESHOLD` | `0.5` | score minimal d'un visage pour YuNet |
| `BLUR_MODEL` | `models/yolo11s_panoramax.onnx` | modèle de détection (autre modèle YOLO exporté en ONNX avec les mêmes classes) |
| `BLUR_MAX_BYTES` | 20 Mo | taille maximale d'une photo |
| `BLUR_JPEG_QUALITY` | `90` | qualité du JPEG renvoyé |

Côté backend, `VIGILO_BLUR_TIMEOUT` (secondes, 60 par défaut) limite l'attente du serveur.

## Tests

```sh
pip install -r requirements.txt
python3 -m unittest discover -s tests -v
```

`tests/fixtures/street.jpg` contient un visage et un panneau, `car.jpg` une voiture et sa plaque ;
les tests vérifient que le visage et la plaque sont masqués et que le panneau et le reste de la
photo sont intacts, y compris pour une plaque en gros plan, un visage lointain et une photo sombre. `tests/blur/compose.sh` (à la racine du dépôt)
teste docker-compose de bout en bout : photo envoyée au backend, stockée floutée.
