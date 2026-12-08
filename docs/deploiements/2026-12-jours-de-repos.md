# Déploiement ponctuel : jours de repos des hôtesses (décembre 2026)

À faire **une seule fois**, au premier déploiement en production qui contient la migration
`2026_12_08_100000_add_rest_days_and_target_week`. La commande est sans risque à relancer.

## Ce que change cette version

- **Jours de repos** : chaque hôtesse a des jours de repos, réglés par le gérant ou le superviseur
  (fenêtre « Objectifs de la semaine »). Si elle travaille un jour de repos en début de semaine
  (le lundi), ses ventes de ce jour comptent pour la **semaine qui vient de se terminer**, pas pour
  la nouvelle. Ses rapports portent le badge « Repos travaillé ».
- **Hors ligne pour tous les rôles** : le gérant, le superviseur et le comptable peuvent consulter
  l'application sans réseau (consultation seule). Le super administrateur est exclu. Rien à faire
  côté serveur : le Service Worker (`public/sw.js`) se met à jour tout seul sur les téléphones.

## Décision métier à appliquer

- **Toutes les hôtesses sont au repos le lundi.**
- Les hôtesses ont travaillé le **lundi 7 décembre 2026** : leurs ventes de ce lundi doivent compter
  pour la semaine précédente (30 novembre – 6 décembre).

La commande `php artisan motriks:repos-lundi` fait les deux : elle met le lundi en jour de repos de
chaque hôtesse, puis range à nouveau ses rapports faits depuis la date donnée.

## Étapes (dans cet ordre)

Suivre la procédure du README (section « Déploiement »), en ajoutant les étapes 6 et 7 :

```bash
# 1. Maintenance
php artisan down --render="errors::503"

# 2. Code (la version testée)
git pull            # ou : git fetch --tags && git checkout <tag>

# 3. Dépendances et compilation
composer install --no-dev --optimize-autoloader
npm ci && npm run build:ssr

# 4. Configuration en cache AVANT la migration (cf. README)
php artisan config:cache

# 5. Migration : ajoute les jours de repos et la semaine d'objectif de chaque rapport
php artisan migrate --force

# 6. Simulation : n'enregistre rien, affiche les hôtesses et leurs rapports du lundi
php artisan motriks:repos-lundi --depuis=2026-12-07 --simulation

# 7. Application réelle
php artisan motriks:repos-lundi --depuis=2026-12-07

# 8. Fin de la procédure habituelle
php artisan route:cache && php artisan view:cache && php artisan event:cache
php artisan queue:restart
php artisan inertia:stop-ssr
php artisan up
```

À l'étape 6, vérifier le tableau : chaque hôtesse est listée, avec le nombre de ses rapports faits
un lundi. La dernière ligne de l'étape 7 indique combien de rapports comptent maintenant pour la
semaine précédente.

## Règles

- **Ne modifier aucune donnée à la main** en base (pas de SQL, pas de tinker) : la commande fait tout.
- Garder `--depuis=2026-12-07` **même si le déploiement a lieu plus tard** : seuls les rapports faits
  un lundi depuis cette date changent de semaine, ceux des autres jours ne bougent pas.
- La commande peut être relancée sans risque : une hôtesse déjà au repos le lundi ne change pas, et
  un rapport déjà rangé ne bouge plus.
- Par défaut, **toutes les entreprises** sont concernées. Pour une seule :
  `--entreprise="Nom exact"` (ou son numéro).
- Ne lancer aucun seeder en production.

## Vérification après déploiement

- Rapports journaliers du lundi 7 décembre : les rapports de ce jour portent le badge
  « Repos travaillé · compte pour la sem. du 30 novembre ».
- Ventes & objectifs, onglet « Semaine dernière » : les ventes du lundi 7 décembre y sont comptées.
- Fenêtre « Objectifs de la semaine » : le « L » (lundi) est allumé pour chaque hôtesse.

## Retour arrière

D'abord, **avec ce code encore en place**, `php artisan migrate:rollback --step=1` : cela défait la
migration (colonnes `users.rest_days`, `daily_reports.target_week` et `daily_reports.on_rest_day`).
Ensuite seulement, revenir au code précédent et suivre la procédure du README.
