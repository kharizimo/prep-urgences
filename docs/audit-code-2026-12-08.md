# Audit code — erreurs, failles, optimisations

> Périmètre : `api/*.php` (PHP 8.2 / MySQL), `app/src/**` (Vue 3 / Vite 8), `app/index.html`, `.htaccess`, dépendances npm.
> Méthode : lecture complète des contrôleurs API (`index`, `engine`, `auth`, `users`, `password`, `roles`, `cors`, `config`), des modules client critiques (`sync`, `db`, `authApi`, `boot`, `store`, `backup`, `scope`), `php -l` sur les 10 fichiers PHP, `vite build`, `npm audit`, comparaison fr/en.
> État audité : arbre de travail (les correctifs i18n/sécurité récents sont **non commités** au-dessus de `bdd5a64`).
> Cet audit ne reproduit aucun secret.

## Verdict

- `php -l` : 10/10 fichiers OK. `vite build` : OK (2,3 s) mais chunk principal de **8,92 Mo / 905 Ko gzip**.
- Les protections de l'audit précédent (`docs/audit-i18n-securite.md`) sont partiellement en place : sync/admin/évaluations authentifiés (`api/index.php:61-69`), périmètre provincial serveur sur push/pull (`api/engine.php:341-527`), permission `evaluation.validate` sur la transition, jeton envoyé par le client (`app/src/sync.js:59-65`), OTP non journalisé en production, Sidebar dynamique, transactions Dexie dans `EvaluationDetail`/`evaluationDelete`, parité i18n fr/en (554/554 clés).
- **Il reste des failles critiques exploitables**, dont deux élévations de privilège côté serveur.

---

## P0 — Critique

### C1. Push du référentiel sans aucun contrôle de rôle

`api/engine.php:252-282` : `authorizedEvaluationRows()` n'est appliqué qu'à `evaluations`, `evaluation_piliers`, `evaluation_exigences`. Toutes les autres tables (`provinces`, `zones_sante`, `aires_sante`, `ess`, `menaces`, `piliers`, `exigences`) sont upsertées pour **tout compte authentifié**, y compris `Observateur` (rôle censé être en lecture seule) — alors que les permissions `sanitaire.create/edit/delete` existent dans `api/roles.php:70-73` mais ne sont jamais vérifiées côté serveur (uniquement masquage UI, `ReferentielSante.vue:415,507,509`).

Exploit : avec un jeton Observateur, `POST ?c=sync&action=push` avec `{"menaces":[{"id":"…","lib":"x","deleted":true}]}` écrase/supprime le référentiel, qui se propage ensuite à tous les terminaux par le pull.

Correctif : mapper chaque table vers sa permission dans `push()` (référentiel → `sanitaire.create/edit/delete` selon création/update/`deleted`, comme pour les évaluations), refuser silencieusement les lignes non autorisées (même contrat `confirmed` que l'existant).

### C2. Élévation Admin → Master par changement d'e-mail (encore ouverte)

`api/users.php:384-456` (`validate()`) : la garde « un Admin ne gère pas un compte Master » n'est vérifiée que si le payload contient `etat` (lignes 426-429) ou `role` (lignes 446-453). Un payload `{id, email}` seul ne déclenche **aucune** garde : un Admin peut modifier l'e-mail (ou le nom, la province) du compte Master. La garde UI (`Users.vue:90-94`) est contournable en curl.

Chaîne complète : Admin change l'e-mail du Master → `password/request` envoie l'OTP à l'attaquant → `password/apply` → connexion en Master.

Correctif : en tête de `validate()`, si `$row` est Master et que l'acteur n'a pas `users.manage.master`, rejeter tout update (quel que soit le champ). En complément : révoquer les sessions après changement d'e-mail, notifier l'ancienne et la nouvelle adresse.

### C3. Identifiants de production en clair dans Git

`api/config.ini:1-5` (section `[online]`) contient les identifiants MySQL de production et le fichier est **versionné** (`git ls-files`, présent dans `HEAD` donc dans l'historique).

Correctif immédiat (dans cet ordre) : **révoquer/rotater le mot de passe MySQL** (le considérer compromis), sortir `config.ini` du dépôt (exemple `config.ini.example` + `.gitignore`), le placer hors racine web ou en variables d'environnement, purger l'historique (`git filter-repo`) si le dépôt a été partagé.

### C4. Comptes par défaut à mot de passe connu

`api/auth.php:77-78` : `SEED_ON_EMPTY = true`, `SEED_PASSWORD = 'Prep@2026'` ; `ensureSeed()` (lignes 174-206) crée un Master `master@prep-sante.cd` sur toute base vide — donc sur tout nouvel environnement (recréation de base, préproduction, restauration).

Correctif : `false` en production ; bootstrap CLI générant un mot de passe aléatoire affiché une fois ; changement forcé à la première connexion.

### C5. Surface web exposée si la racine web est la racine du dépôt

Aucun `.htaccess` à la racine. Si le docroot Apache/Nginx pointe sur le dépôt entier (au lieu de `app/dist` + alias `/api`), sont directement téléchargeables/exécutables :

- `ignore/test_login2.php` : connexion Master automatique avec le mot de passe par défaut codé en dur + `var_dump` du jeton ;
- `ignore/core.sql` : dump de base (journal `auth_attempt` notamment) ;
- `ignore/test_*.php`, `docs/` (audits), `app/src/**` (sources), `app/src/fixture/ESS.json` (5,7 Mo).

Et dans le docroot API :

- `api/admin.php` : page publique d'administration (les actions renvoient 401 sans jeton, la page est donc cassée — son JS n'envoie aucun jeton — mais elle expose endpoints et intentions) ;
- `api/test_login_cli.php` : aucun garde `PHP_SAPI !== 'cli'`, exécutable via le web.

`api/.htaccess` protège `config.ini`/`api.log`/`*.sql` du dossier `api/` **uniquement** sous Apache avec `AllowOverride` effectif.

Correctif : docroot = `app/dist` uniquement, `/api` en alias ; supprimer `admin.php` et `test_login_cli.php` du docroot ; déplacer `ignore/` hors arborescence servie ; vérifier par `curl -I` sur les chemins ci-dessus.

### C6. Le build de production embarque l'URL API `localhost`

`app/index.html:11-22` : `mode: 'offline'`, `url_offline: 'http://localhost/www/…/api/'`. Le `dist/index.html` produit contient exactement la même chose : déployé tel quel, l'API est cherchée sur la machine du **visiteur**. Aucun remplacement n'existe dans le projet (pas de `.env`, pas de script de post-build).

Correctif : URL résolue au build (`VITE_API_URL`, import.meta.env) ou même origine `/api/` par défaut, et échec du build si `localhost` subsiste dans le bundle de production.

---

## P1 — Élevée

| # | Faille | Emplacements | Correctif |
|---|---|---|---|
| E1 | **Admin peut purger et exporter toute la base** : garde `remote.view` (Master+Admin) commune à export *et* purge ; `purgeAll()` fait des `TRUNCATE` de toutes les tables ; exports non filtrés par province (contrairement au pull) | `api/index.php:62,163-179`, `api/engine.php:573-593,688-723` | Permission `remote.purge` réservée Master ; `remote.export` scopé province pour Admin ; exiger POST ; journal d'audit ; export chiffré/hors webroot |
| E2 | **Validation d'évaluation incomplète côté serveur** : passage à `Valide` sans contrôle de complétude (des exigences non statuées passent) ; une évaluation déjà validée reste modifiable par un simple `evaluation.edit` (le contrôle de transition ne couvre que Brouillon→Valide) ; `score` non borné (0–100), `statut`/`cote`/`etat`/`axe` sans énumération ni contrôle de longueur | `api/engine.php:464-485,795-808` | Règles serveur : refus Valide si enfant non traité ; verrouillage des validées hors Master/correction tracée ; énumérations + bornes (même liste que le client) |
| E3 | **Détails d'erreurs internes renvoyés au client** : `catch (Throwable)` renvoie `$e->getMessage()` (messages SQL, chemins) ; la route `home` expose le `launcher` et la liste des routes sans auth | `api/index.php:180-198` | Réponse 500 générique + `code: server.error`, détail en `error_log` uniquement |
| E4 | **CORS production permissif** : `allow_any_origin=true` (`api/config.ini:16`) ⇒ toute origine reflétée avec `Access-Control-Allow-Credentials: true` ; même en mode liste blanche, `null`, LAN privé et localhost restent toujours acceptés | `api/cors.php:86,89-103,125` | `false` en prod, origines exactes de `allowed_origins` uniquement |
| E5 | **Déconnexion sans purge des données locales** : `logout()` efface jeton/session mais pas IndexedDB — sur un poste partagé, l'utilisateur suivant voit les évaluations du précédent et peut pousser ses modifications en attente sous son propre jeton | `app/src/store.js:145-151` | Vider la base (ou base par utilisateur) à la déconnexion ; décision explicite poste partagé/poste fixe |
| E6 | **Aucune limite de taille/volume sur push/pull** : corps entier décodé en mémoire, pas de plafond lignes/octets ; le pull renvoie toute la base à chaque client toutes les 120 s | `api/index.php:41`, `api/engine.php:252-285,298-339` | Limites (requête, lignes/table, champs) avec 413 JSON ; pull delta `?since=` |
| E7 | **Énumération de comptes par le reset OTP** : l'existence du compte est testée *avant* les compteurs anti-abus (un compte existant finit par obtenir « Trop de demandes… », un inexistant jamais) et le chemin existant envoie un vrai mail (délai mesurable) | `api/password.php:229-245,275` | Compteurs et réponse identiques dans les deux cas (enregistrer une demande fictive si compte absent) |
| E8 | **Contournement cooldown anti-abus OTP** : `purge()` supprime les OTP consommés/expirés ; `countLastHour()` et le cooldown ne voient donc plus les demandes terminées → après un `verify`, on peut redemander immédiatement, en boucle (relais d'e-mails) | `api/password.php:135-141,192-199,248-258` | Journal de demandes séparé, conservé ≥ 1 h, non purgé avec les OTP |
| E9 | **Journaux dans la racine web** : `api/api.log` (e-mails, erreurs DB avec hôte/chemin) protégé seulement par `.htaccess` Apache | `api/config.php:32`, `api/auth.php:642`, `api/password.php:491` | Chemin de log hors webroot via `config.ini`/environnement ; rotation |
| E10 | **Pas d'en-têtes de sécurité ni CSP** ; Bootstrap/Icons chargés depuis jsDelivr **sans SRI** dans une app « offline-first » (panne CDN = UI cassée ; compromission CDN = XSS ⇒ vol du jeton en `localStorage`) | `app/index.html:7-8,37`, `app/src/authApi.js:42-65` | `Content-Security-Policy`, `X-Content-Type-Options`, `Strict-Transport-Security` (`.htaccess` racine + `dist`) ; bootstrap vendorié localement ou SRI |
| E11 | **Dépendances vulnérables** : `npm audit` → 3 high (DOMPurify via la chaîne jsPDF, `source-map-js`, Vite dev) | `app/package-lock.json` | `npm audit fix` + montée de version jsPDF, re-test PDF, audit en CI |
| E12 | **OTP haché en SHA-256 rapide** : un code à 6 chiffres (900 000 valeurs) lié à l'e-mail se retrouve en force brute immédiate après fuite de la table `password_otp` | `api/password.php:173-176,180-183` | `password_hash` (bcrypt) pour le code OTP, ou HMAC avec pepper en variable d'environnement |

## P2 — Bugs et robustesse

1. **Création d'évaluation non transactionnelle** (`FormView.vue:264,293,327`) : si `bulkAdd(exigences)` échoue, évaluation+piliers orphelins persistent en Brouillon ; un nouvel essai crée un doublon (nouvel UUID). Envelopper les 3 écritures dans `db.transaction('rw', …)`. Au passage, `await syncNow()` (`:332`) peut bloquer la modale (plusieurs lots × 45 s) — appliquer le modèle `triggerSync()` de `EvaluationDetail.vue:201`.
2. **`Filtre.vue:129`** : `EntiteDisabled` teste `['Provinces']`, valeur absente des niveaux (`store.js:12`) ⇒ le filtre Entité n'est jamais désactivé.
3. **`Evaluations.vue:93`** : `currentAxe = STATES.axe || 'Global'` impose l'axe Global si l'utilisateur n'a pas utilisé le toggle de l'accueil ⇒ évaluations Hopitaux/Rapide invisibles depuis un lien direct. Ajouter « Tous les axes ».
4. **Données factices livrées** : `Evolution.vue:14` (74 % codé en dur) montée avec `d-none` (`HomePage.vue:22`) ; page **`/test`** en production (`route.js:42`). Supprimer composant et route.
5. **Import de sauvegarde** : seul le *premier* FK de chaque table est contrôlé à l'import (`backup.js:250`, `FOREIGN_KEYS.find`) — les autres (ex. `ess.aire_sante_id`, `aires_sante.zone_sante_id`) peuvent réintroduire des orphelins ; `inspectBackup` les détecte mais l'import ne les exclut pas.
6. **Erreurs réseau sync muettes** : `fetchJson` jette le corps JSON sur `!res.ok` (`sync.js:87`) — les refus 401/403 (message serveur) sont perdus et aucune déconnexion n'est déclenchée ; la session expirée retente toutes les 120 s indéfiniment.
7. **Dernier-écrivain-gagne sur horloge client** : la fusion pull compare des `update_at` fournis par les clients (`sync.js:501-512`) — une horloge décalée/malveillante écrase des versions serveur plus récentes. Le serveur devrait estampiller `update_at` (ou un compteur de révision) à la réception.
8. **DDL à chaque requête** : `AuthApi::__construct` exécute 3 `CREATE TABLE IF NOT EXISTS` + 7 requêtes `information_schema` à **chaque appel API** (`auth.php:82-87,92-169`), idem `PasswordApi` et `ensureTable/ensureColumns` par table sur `pull` (`engine.php:298-304`) ; course possible sur `ensureSeed` (deux premiers hits simultanés ⇒ exception). Migrations au déploiement + garde statique.
9. **`findResetToken()` balaye toutes les lignes actives** (`password.php:364-374`) : indexer sur le hash du jeton seul (aléatoire 256 bits, lier à l'e-mail est inutile).
10. **Provinces du seed incohérentes** : `Nord-Kivu`/`Haut-Katanga` (`auth.php:182-184`) vs `Nord Kivu` du référentiel — rattrapé par la normalisation de scope, mais les libellés bruts fuient dans les listes.
11. **Hygiène** : `console.log` en prod (`db.js:170,313`), ~15 `alert()`/`confirm()` bloquants restants (Users, FormView, EvaluationDetail…), table Dexie `users` legacy devenue morte, `ESS.json` (5,7 Mo) versionné mais jamais importé, en-tête de `password.php:35-39` décrivant un comportement dev aujourd'hui désactivé.
12. **Architecture (dette connue, chantier §2.9 de l'audit précédent toujours ouvert)** : les libellés servent de clés (`evaluations.province/niveau/entite/axe`, clé de consolidation `consolidation.js:20-26` ↔ `engine.php:645-651`, résolution ESS/carte par `lib`). Introduire `*_code`/`province_id`/`entite_id` avant toute traduction des données.
13. **i18n** : parité fr/en vérifiée (554 clés), mais `health.levels.ess.children` est vide en anglais (repli FR silencieux) ; les messages d'erreur API restent des phrases FR sans `code` stable (sauf refus d'accès) ⇒ non traduisibles côté client.

## Points déjà sains (vérifiés)

- Requêtes préparées partout côté PHP ; aucune concaténation de saisie dans le SQL (les parties dynamiques sont allowlistées : noms de tables/colonnes des schémas, `quote()` sur les `IN (…)`).
- bcrypt serveur, hash factice anti-oracle temporel au login, throttle e-mail (8/15 min) et IP (50/h), jetons de session aléatoires 256 bits stockés hashés SHA-256, révocation à la déconnexion/blocage/suppression/changement de mot de passe, expiration 8 h.
- OTP : usage unique, 5 essais, expiration 10 min, jeton de reset 15 min, réponse anti-énumération au login et (hors E7) au reset.
- Aucun `v-html`/`innerHTML`/`eval` dans `app/src` ; Vue échappe par défaut.
- `api/.htaccess` dénie `config.ini`/`api.log`/`*.sql` (sous réserve Apache + `AllowOverride`).
- `php -l` propre, `vite build` propre.

## Optimisations proposées (par gain attendu)

### 1. Bundle initial : 8,92 Mo → viser < 300 Ko gzip sur la page de login

- Routes paresseuses : toutes les pages sont importées statiquement (`route.js:2-15`) ⇒ `component: () => import('./pages/…')`.
- `seed.json` (9,3 Mo) importé en dur (`db.js:2`) alors qu'il ne sert que si Dexie est vide ⇒ `import()` dynamique au premier boot, ou JSON statique servi sous `/assets/` et fetché/cacheable (Cache API) une seule fois. Idem fixtures menaces eager (`db.js:4-7`, ~480 Ko) : le pull serveur suffit après le premier login.
- jsPDF + html2canvas + DOMPurify (≈380 Ko) chargés dès le login via `EvaluationDetail.vue:8-9` ⇒ import dynamique dans `openReport()`.
- `rdc-provinces.js` (486 Ko) : ne charger qu'avec la carte (route paresseuse de l'accueil).
- Supprimer du dépôt : `fixture/ESS.json` (5,7 Mo, jamais importé).

### 2. Synchronisation : le coût dominant en bande passante/animation des serveurs

- Pull **delta** : `?since=<révision serveur>` ou ETag/304 ; aujourd'hui chaque cycle (120 s, par client) rapatrie `SELECT *` de 10 tables dont 22 865 ESS (`engine.php:298-339`), puis le client recompare tout (`sync.js:454-523`).
- Filtrer le périmètre provincial en SQL (colonne `province_code` normalisée à l'écriture) au lieu de charger toutes les évaluations pour les filtrer en PHP (`engine.php:311-336`).
- Pause si `document.hidden` / hors-ligne, backoff exponentiel + jitter plutôt que 120 s fixe (`sync.js:138-153`).
- Compression HTTP (Brotli/deflate) : vérifier qu'elle est active sur l'hébergement, le JSON de pull y réagit très bien.

### 3. Serveur : supprimer le DDL par requête

- Migrations SQL jouées au déploiement (`auth_users`, `auth_session`, `auth_attempt`, `password_otp`, `password_reset`, tables miroir) ; `ensureSchema/ensureColumns` réservés au CLI. Gain : ~15 requêtes `information_schema`/DDL par appel API en moins.
- Index manquants : `evaluations(etat, deleted, update_at)`, `auth_attempt(email, success, create_at)`, `password_otp(email, consumed, id)`, `evaluation_piliers(evaluation_id)` (déjà partiel).

### 4. Client : requêtes Dexie ciblées et calculs mémoïsés

- `loadScopedEvaluations` lit toute la table puis filtre (`scope.js:55-60`) alors que `province` est indexé ; les écrans répètent le schéma (`toArray` + filtres mémoire). Utiliser `where('province').equals(…)` et les index composés existants.
- `EvaluationDetail` recalcule les scores par filtres imbriqués pilier×exigence à chaque frappe O(P×E) (`:77-106`) : pré-grouper les exigences par pilier une fois (Map).
- `ensureSyncFields` balaie toutes les tables auditables à chaque boot (`db.js:295-314`) : limiter aux migrations de version Dexie.

### 5. Qualité / exploitation

- **Zéro test, zéro CI** : ajouter un pipeline minimal — `php -l api/`, `vite build`, `npm audit` (seuil), script de parité i18n (les 554 clés vérifiées à la main ici), et un smoke-test curl (401 sans jeton sur `sync/pull`, `admin/purge`, `config.ini`, `core.sql`).
- Codes d'erreur stables dans l'API (`{code, error}`) pour traduire côté client et fiabiliser les tests.
- Journal d'audit serveur pour purge/export/changements de rôle (aujourd'hui seul `error_log` applicatif).
- Vend coriser Bootstrap localement (gain offline réel + suppression du risque CDN, cf. E10).

## Ordre de correction recommandé

1. **Jour 0** : C3 (rotation des identifiants), C1 + C2 (deux gardes serveur de quelques lignes), vérifier C5 par curl, basculer `allow_any_origin` (E4) et `SEED_ON_EMPTY` (C4).
2. **Semaine 1** : E1 (purge Master-only), E2 (validation serveur des évaluations), E3 (erreurs génériques), C6 (URL API au build), décommissionner `admin.php`/`test_login_cli.php`/route `/test`, `npm audit fix`.
3. **Ensuite** : E5–E12, bugs P2 (transaction FormView, Filtre, axe par défaut, FK d'import), puis optimisations bundle (§1) et pull delta (§2), enfin migration des codes métier (P2-12) avant toute extension i18n des données.
