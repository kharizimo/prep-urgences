# Audit — texte en dur, internationalisation et sécurité

> Périmètre : `app/src` (Vue 3 / Vite), `api/` (PHP / MySQL), fixtures et base Dexie.
> Date : 19 novembre 2026.
> Ce document est une analyse ; **aucun correctif de sécurité n'a été appliqué**.

---

## 0. Résumé exécutif

| Sujet | Constat | Priorité |
|---|---|---|
| Texte en dur | ~370 chaînes visibles dans les templates/attributs, réparties sur ~45 fichiers, plus le PDF, le CSV, les messages d'erreur API et les titres HTML. | P1 |
| i18n | Faisable sans réécriture lourde **à condition de séparer** catalogue d'interface (statique) et dictionnaire métier (base de données). | P1 |
| Sécurité | 4 failles critiques : sync sans authentification, admin sans authentification, `admin.php` public, élévation Admin → Master par changement d'e-mail. | **P0** |
| Architecture | Les libellés métier (`province`, `niveau`, `axe`, `etat`, `role`) servent aujourd'hui de **clés fonctionnelles**. Les traduire en place casserait filtres, consolidation, carte et synchronisation. | **P0 pour l'i18n** |
| Bugs | Filtre « entité » jamais désactivé, filtre axe imposé sur la liste, validation métier uniquement côté client, données de démo dans `Evolution.vue`, absence de transaction à la création. | P1–P2 |

**Décision structurante recommandée** : introduire des **codes stables** (`province_id`, `niveau_code`, `axe_code`, `etat_code`, `role_code`) et ne traduire que l'**affichage**. Ne jamais traduire une valeur stockée.

---

## 1. Cartographie du texte

### 1.1 Méthode

Inventaire automatique des nœuds texte de templates, des attributs (`placeholder`, `title`, `aria-label`, `alt`, `label`) et des chaînes françaises dans les scripts. Les commentaires et les données de test ont été écartés du décompte final.

Fichiers les plus concernés :

| Fichier | Nœuds texte | Attributs | Chaînes script |
|---|---:|---:|---:|
| `pages/Referentiel.vue` | 44 | 12 | 6 |
| `pages/Remote.vue` | 41 | 1 | 6 |
| `pages/EvaluationDetail.vue` | 17 | 1 | 24 |
| `pages/ReferentielSante.vue` | 12 | 5 | 24 |
| `pages/Users.vue` | 25 | 8 | 8 |
| `components/home-page/CarteRDC.vue` | 14 | 3 | 4 |
| `components/Navbar.vue` | 14 | 2 | 4 |
| `components/evaluations/FormView.vue` | 9 | 4 | 5 |
| `pages/Evaluations.vue` | 12 | 4 | 2 |
| `pages/Login.vue` | 15 | 2 | 1 |
| `components/evaluation-detail/Sidebar.vue` | 12 | 1 | 0 |
| `pages/PasswordForgot.vue` | 9 | 1 | 2 |
| `components/evaluations/Filtre.vue` | 11 | 0 | 0 |
| `components/home-page/Evaluations.vue` | 10 | 1 | 0 |
| `components/home-page/Evolution.vue` | 10 | 1 | 0 |
| `pages/PasswordNew.vue` | 8 | 3 | 0 |
| `pages/PasswordOtp.vue` | 8 | 0 | 0 |
| `index.html` | 0 | 0 | 3 (titre + `lang`) |

### 1.2 Ce qui vient déjà de la base ou des fixtures

Ces valeurs **ne doivent pas être traduites en place** : ce sont des données, pas de l'interface.

| Donnée | Source | Exemple | Remarque |
|---|---|---|---|
| Menaces | fixtures `app/src/fixture/menaces/*.json`, table `menaces` | `Choléra`, `MVE` | `lib` français uniquement |
| Piliers | fixtures / `piliers` | `Coordination`, `Surveillance épidémiologique` | `lib` français uniquement |
| Exigences | fixtures / `exigences` | `Existe-t-il un plan… ?` | `lib` français uniquement |
| Provinces | `seed.json` / `provinces` | `Kinshasa`, `Nord Kivu` | **sert de clé** dans `evaluations.province` |
| Zones / aires / ESS | `seed.json` / tables dédiées | `Fungurume`, `Mpala` | **sert de clé** dans `evaluations.entite` |
| Niveaux | `store.CONSTANTES.niveau` **codé en dur** | `DPS`, `Zones de santé` | **sert de clé** dans `evaluations.niveau` |
| Axes | `store.CONSTANTES.axe` **codé en dur** | `Global`, `Hopitaux`, `Rapide` | **sert de clé** dans `evaluations.axe` |
| États d'évaluation | code + base | `Brouillon`, `Valide` | **sert de clé** dans `consolidation.js` |
| Statuts d'exigence | base | `OUI`, `NON`, `''` (N/A) | **sert de clé** dans les calculs |
| Rôles | `auth.js` / `roles.php` | `Master`, `Admin` | **sert de clé** dans les permissions |
| Textes libres | saisie utilisateur | participants, commentaires, lacunes, actions | **ne jamais traduire** |

> Conséquence : traduire `Kinshasa` en `Kinshasa`/`Kinshasa` ne pose pas de problème, mais traduire `Nord Kivu` en `North Kivu` dans la table `provinces` casserait `ess.js` (`resolveProvince` compare `lib`), la carte RDC (`RDC_PROVINCES[].name`) et toutes les évaluations qui stockent `province = 'Nord Kivu'`.

### 1.3 Texte codé en dur — inventaire par catégorie

#### A. Navigation et structure

- `components/Navbar.vue` : menu, libellés, sélecteur de langue **volontairement non fonctionnel** (`langueCourante` local, aucun appel de traduction).
- `components/Header.vue` : « Dashboard », « Vue d'ensemble des evaluations ».
- `components/Footer.vue` : « Projet de UG-PDSS © 2026 », « Plateforme sanitaires propulsé par ».
- `index.html` : `<html lang="en">`, `<title>Suivi des préparations</title>`.
- `route.js` : aucune chaîne visible, mais les titres de pages sont dans les composants.

#### B. Authentification et mot de passe

- `pages/Login.vue` : « Connexion », « Email », « Mot de passe », placeholders, messages.
- `pages/PasswordForgot.vue` : « Récupération du compte », « Mot de passe oublié ? », textes d'aide.
- `pages/PasswordOtp.vue` : « Étape 2 sur 3 », « Code de vérification », consignes.
- `pages/PasswordNew.vue` : « Étape 3 sur 3 », « Nouveau mot de passe », règles de complexité.
- `authApi.js`, `passwordReset.js` : messages d'erreur réseau/session en français.
- `api/auth.php`, `api/password.php`, `api/users.php` : tous les `error` sont des phrases françaises renvoyées au client.

#### C. Tableau de bord

- `home-page/CarteRDC.vue` : titre, description, libellés de provinces (via `RDC_PROVINCES`), infobulles.
- `home-page/Filter.vue` : « Province », « Aucune province avec une évaluation pour cet axe ».
- `home-page/Indicateurs.vue` : « Total evaluations », « Alerte rouge », « Suivi rapproché ».
- `home-page/NiveauPrep.vue` : « Niveau de préparation », « Score moyen… », statuts `Alerte rouge` / `Partiel` / `Conforme`.
- `home-page/Evaluations.vue` : en-têtes de tableau (`Menace`, `Province`, …), « Aucune évaluation… ».
- `home-page/ScorePilier.vue` : « Scores globaux par pilier », « Aucun pilier… ».
- `home-page/Evolution.vue` : titre + **données de démonstration codées en dur** (`74%`, `fev.`, points SVG). Le composant est masqué par `d-none` dans `HomePage.vue`, mais reste embarqué et faux.
- `AxeToggle.vue` : « Global », « Hôpital préparé », « Rapide ».

#### D. Évaluations

- `pages/Evaluations.vue` : « Nouvelle evaluation », « Liste des evaluations », en-têtes, « Rechercher », badges `Validé` / `En cours`, « Complète », « non statuée ».
- `components/evaluations/Filtre.vue` : « Filtres », « Menace », « Niveau », « Toutes les niveaux » *(faute)*, « Province », « Entité », « Évaluations courantes uniquement », texte d'aide.
- `components/evaluations/FormView.vue` : libellés, placeholders, « Champs requis manquants », « Annuler », « Enregistrer », « Enregistrement… », messages `alert()`.
- `components/Modal.vue` : `aria-label="Fermer"` (le titre vient du parent).

#### E. Détail d'évaluation

- `pages/EvaluationDetail.vue` : titres, en-têtes, boutons « Enregistrer », « Valider », « Validée », « Exporter PDF », messages.
- `components/evaluation-detail/Sidebar.vue` : « Niveau de preparation », « Méta données », « Partiel » **codé en dur même si le score change**, commentaire critique figé.
- `components/evaluation-detail/StatutToggle.vue` : « OUI », « NON », « N/A » + `aria-label="Reponse E01"` figé.
- `components/evaluation-detail/CoteToggle.vue` : `aria-label` construit avec `code`.
- `reportFields` : `Argument`, `Preuve / référence`, `Commentaires`, `Lacunes`, `Points d'action`, `Responsables`, `Délai`, `Ressources`, `Partenaires`, `Observation`.
- `openReport()` : titre du PDF, métadonnées (`Score global`, `Menace`, `Province`, `Niveau`, `Entité`, `Axe d'évaluation`, `Période`, `État`, `Participants`), « Scores par pilier », etc.

#### F. Référentiel et administration

- `pages/Referentiel.vue` : onglets `Menaces` / `Piliers` / `Exigences`, formulaires, messages, confirmations.
- `pages/ReferentielSante.vue` : `Provinces`, `Zones de santé`, `Aires de santé`, `ESS`, colonnes, pagination, messages.
- `pages/Users.vue` : « Administration », « Gestion des utilisateurs », rôles, états, boutons, confirmations.
- `pages/Remote.vue` : « Sauvegarde et nettoyage », actions, avertissements, résultats.
- `pages/EvaluationActivityPlan.vue` : `columns` (`Pilier`, `Exigence`, `Lacune`, `Point d'action`, `Responsable`, `Délai`, `Partenaire`, `Ressource`) + en-têtes CSV.

#### G. Accessibilité et attributs

- `placeholder`, `aria-label`, `title` : nombreux, souvent en français (`Rechercher`, `Revenir en haut de la page`, `Filtrer les axes`, `Fermer`, `Reponse E01`, etc.).
- `LangFlag.vue` : `aria-label="Français"`, `"English"`, `"Español"`.

#### H. Messages serveur

Toutes les erreurs API sont des phrases françaises :
`Session absente ou expirée. Reconnectez-vous.`, `Identifiants incorrects.`, `Seul un compte Master peut attribuer le rôle Master.`, etc.
Elles sont affichées telles quelles par `authApi.js`, `usersApi.js`, `passwordReset.js`.
**Recommandation** : renvoyer un `code` stable (`auth.invalid_credentials`) + un message français de secours ; le client traduit le code.

#### I. Chiffrage

- ~370 chaînes d'interface (templates + attributs).
- ~60 messages d'erreur/aide dans les scripts et l'API.
- 3 zones à fort risque : **PDF**, **CSV**, **messages API**.
- 2 zones à supprimer ou brancher : `Evolution.vue` (données factices), `Sidebar.vue` (statut figé).
- Effet de bord : `index.html` est en `lang="en"` alors que toute l'interface est en français.

---

## 2. Architecture i18n proposée

### 2.1 Deux couches, jamais mélangées

```
┌──────────────────────────────────────────────┐
│  Couche 1 — Catalogue d'interface (statique)  │
│  Clés sémantiques → chaînes, embarquées       │
│  fr.json / en.json / es.json                  │
└──────────────────────────────────────────────┘

┌──────────────────────────────────────────────┐
│  Couche 2 — Dictionnaire métier (dynamique)   │
│  entity + entity_id + field + locale → value  │
│  Table Dexie `translations` + table MySQL     │
└──────────────────────────────────────────────┘

┌──────────────────────────────────────────────┐
│  Couche 0 — Valeurs métier (jamais traduites) │
│  codes : axe_code, niveau_code, etat_code,    │
│  statut, cote, role_code, province_id…        │
└──────────────────────────────────────────────┘
```

**Règle d'or** : une valeur stockée est un **code** ; un libellé est un **rendu**. On ne stocke jamais `"Nord Kivu"` comme clé, on stocke `province_id` ou `province_code`.

### 2.2 Pourquoi les libellés actuels sont un piège

Aujourd'hui :

- `evaluations.province` contient `"Nord Kivu"` (libellé).
- `evaluations.niveau` contient `"Zones de santé"`.
- `evaluations.axe` contient `"Hopitaux"` (et parfois `"Hopital"` ou `"Hôpital préparé"`).
- `evaluations.etat` contient `"Brouillon"` / `"Valide"`.
- `consolidation.js` construit l'identité avec ces valeurs :
  `axe | menace_id | province | niveau | entite`.
- `ess.js` résout une province par `lib`.
- `CarteRDC.vue` fait correspondre `RDC_PROVINCES[].name` aux libellés de la base.

Traduire `provinces.lib` ou `niveau` en place :

1. casse `resolveProvince` (recherche par libellé) ;
2. casse la carte (noms français) ;
3. casse la consolidation (deux évaluations identiques deviennent deux identités) ;
4. casse les filtres (`evaluation.niveau === store.STATES.niveau`) ;
5. crée des doublons de référentiel au prochain pull.

### 2.3 Constitution du dictionnaire d'interface

#### Format des clés

Utiliser des clés **stables, hiérarchiques, orientées sens** :

```json
{
  "nav": {
    "dashboard": "Tableau de bord",
    "evaluations": "Évaluations",
    "settings": "Paramètres",
    "logout": "Déconnexion"
  },
  "evaluations": {
    "list": {
      "title": "Liste des évaluations",
      "search": "Rechercher",
      "empty": "Aucune évaluation pour cette sélection."
    },
    "filters": {
      "currentOnly": {
        "label": "Évaluations courantes uniquement",
        "help": "N'afficher que la version validée la plus récente pour chaque axe, menace, province, niveau et entité."
      }
    },
    "form": {
      "requiredMissing": "Champs requis manquants : {fields}",
      "saving": "Enregistrement…"
    }
  },
  "common": {
    "yes": "OUI",
    "no": "NON",
    "na": "N/A",
    "cancel": "Annuler",
    "save": "Enregistrer",
    "close": "Fermer"
  }
}
```

Bonnes pratiques :

- **Ne pas** utiliser la phrase française comme clé (`"Enregistrer"`), sinon la moindre virgule casse les traductions.
- **Ne pas** concaténer des morceaux de phrase. Utiliser l'interpolation :
  `"Impossible de valider : {count} exigence(s) non statuée(s)."`
- **Pluriels** : ICU MessageFormat (`{count, plural, one {…} other {…}}`) ou fonction dédiée. Le français et l'anglais n'ont pas les mêmes règles ; l'espagnol non plus.
- **Genres** : éviter les accords dynamiques non prévus.
- **Longueur** : prévoir 30–40 % de marge (allemand, anglais).
- **Contexte** : chaque clé doit avoir une description (`description`, `maxLength`, `screenshot`) dans un fichier de métadonnées pour les traducteurs.
- **Échappement** : jamais de `v-html` avec une traduction ; toujours de l'interpolation texte.

#### Portée

| Élément | Traduit ? | Où |
|---|---|---|
| Libellés de champs, boutons, menus | Oui | catalogue |
| Messages de validation, erreurs, confirmations | Oui | catalogue + codes API |
| En-têtes de tableaux, PDF, CSV | Oui | catalogue |
| `aria-label`, `title`, `placeholder` | Oui | catalogue |
| Noms de menaces/piliers/exigences | Oui | dictionnaire métier |
| Noms de provinces/zones/aires/ESS | Oui | dictionnaire métier |
| Niveaux et axes | Oui (affichage) | catalogue (codes stables) |
| États, statuts, rôles | Oui (affichage) | catalogue (codes stables) |
| Commentaires, participants, lacunes | **Non** | saisie utilisateur |
| Codes (`P01`, `E01`, UUID) | **Non** | données |

### 2.4 Dictionnaire métier : schéma recommandé

#### Option A — colonnes par langue (simple, limitée)

```sql
alter table menaces add column lib_en text null;
alter table menaces add column lib_es text null;
```

Avantages : requêtes simples, pas de jointure.
Inconvénients : migration à chaque langue, duplication, pas d'historique, pas de workflow, lourd sur 10 tables.

#### Option B — table de traductions (recommandée)

```sql
create table translations (
  id            varchar(64)  not null,
  entity        varchar(40)  not null,   -- 'menace', 'pilier', 'exigence', 'province', 'zone_sante', 'aire_sante', 'ess'
  entity_id     varchar(64)  not null,
  field         varchar(40)  not null,   -- 'lib', 'description', 'nature'
  locale        varchar(10)  not null,   -- 'fr', 'en', 'es'
  value         text         not null,
  status        varchar(16)  not null default 'published', -- draft | reviewed | published
  source        varchar(16)  not null default 'manual',    -- manual | import | seed
  create_at     datetime     not null,
  update_at     datetime     not null,
  sync_status   varchar(24)  not null default 'synced',
  deleted       tinyint(1)   not null default 0,
  primary key (id),
  unique key uq_translation (entity, entity_id, field, locale),
  key idx_translation_lookup (entity, entity_id, locale),
  key idx_translation_locale (locale, status)
) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci;
```

Côté Dexie :

```js
db.version(9).stores({
  translations: 'id, [entity+entity_id+field+locale], entity, entity_id, locale, status, update_at, sync_status, deleted'
})
```

Avantages :

- une seule table, une seule migration pour toutes les langues ;
- synchronisation identique aux autres tables (push/pull, tombstones, audit) ;
- traduction partielle possible (fallback `fr`) ;
- workflow éditorial et audit ;
- pas de modification des tables métier existantes.

Inconvénient : une jointure / un chargement supplémentaire. On le compense par un **cache mémoire** :

```js
// clé : `${entity}:${entityId}:${field}:${locale}`
const cache = new Map()
const tEntity = (entity, id, field, locale) =>
  cache.get(`${entity}:${id}:${field}:${locale}`)
  ?? cache.get(`${entity}:${id}:${field}:fr`)   // repli
  ?? null
```

#### Résolution des libellés dénormalisés

`evaluations.menace_lib`, `evaluation_piliers.lib` et `evaluation_exigences.lib` sont des **copies** faites à la création. Pour l'i18n :

1. résoudre par `menace_id` / `pilier_id` / `exigence_id` dans le référentiel ;
2. utiliser la copie comme **fallback** si la ligne de référence a été supprimée ;
3. conserver la copie pour l'audit et l'export, sans la traduire.

Cela évite de traduire des milliers de copies historiques.

### 2.5 Stockage

| Élément | Emplacement | Chargement |
|---|---|---|
| Catalogue `fr` | `app/src/i18n/locales/fr.json` | eager (fallback) |
| Catalogues `en`, `es` | `app/src/i18n/locales/en.json`, `es.json` | lazy `import()` |
| Dictionnaire métier | Dexie `translations` + MySQL `translations` | au boot, puis cache |
| Préférence de langue | `localStorage['prep.locale']` + `auth_users.locale` (optionnel) | au démarrage |
| Langue HTML | `document.documentElement.lang` | à chaque changement |
| Formats | `Intl.DateTimeFormat`, `Intl.NumberFormat`, `Intl.Collator` | à la volée |

Pourquoi des fichiers JSON et pas une table pour l'interface :

- l'interface doit fonctionner **hors ligne** et **avant** le premier pull ;
- les fichiers sont versionnés avec le code, relus en revue, testés en CI ;
- une faute de frappe dans un libellé de bouton ne doit pas dépendre du serveur.

Pourquoi une table pour le métier :

- les menaces/piliers/exigences sont **éditables** dans l'application ;
- ils sont **synchronisés** entre terminaux ;
- ils changent sans redéploiement ;
- ils peuvent être traduits par des personnes non développeuses.

### 2.6 Gestion du dictionnaire

#### Écran d'administration

Route `/parametres/dictionnaire` (ou `/i18n`), réservée à `Master` (publication) et `Admin` (proposition) :

- liste filtrable par `locale`, `entity`, `status`, `manquant` ;
- édition en ligne avec contrôle de longueur ;
- onglet « Manquants » : produits cartésiens `entité × champ × locale` sans valeur ;
- onglet « Non utilisés » : clés du catalogue jamais référencées ;
- bouton « Importer / Exporter CSV » ;
- bouton « Publier » (passe `draft`/`reviewed` → `published`) ;
- historique (`translations_versions`) pour rollback.

#### Import / export CSV

Colonnes :

```csv
entity,entity_id,field,locale,value,status
menace,00000000-0000-0001-0000-000000000000,lib,en,Cholera,published
province,00000000-0000-0000-0000-000000000001,lib,en,Lualaba,published
```

Précautions :

- UTF-8 avec BOM pour Excel ;
- séparateur `;` en français, `,` en anglais (ou forcer `;` et documenter) ;
- protection contre l'injection de formules CSV (`=`, `+`, `-`, `@`) — le modèle existe déjà dans `EvaluationActivityPlan.vue` ;
- validation : `locale` dans la liste, `entity` dans la liste, `field` autorisé, taille max ;
- mode « dry-run » avant écriture.

#### Workflow

```
seed / import ──► draft ──► reviewed ──► published
                    │           │
                    └── rejet ◄─┘
```

- `published` seul est servi par défaut ;
- `draft` visible dans l'écran d'administration ;
- `reviewed` en prévisualisation ;
- journal : `qui`, `quand`, `avant`, `après`.

#### Contrôle en CI

```json
"scripts": {
  "i18n:check": "node scripts/i18n-check.mjs"
}
```

Le script vérifie :

1. parité des clés entre `fr.json`, `en.json`, `es.json` ;
2. clés vides ou valeurs identiques au français (avertissement) ;
3. clés utilisées dans le code mais absentes du catalogue ;
4. clés du catalogue jamais utilisées ;
5. chaînes françaises restantes dans les templates (liste blanche pour les données de test).

### 2.7 Intégration Vue

#### Option 1 — module maison (léger, suffisant)

```js
// app/src/i18n/index.js
import { ref, computed } from 'vue'
import fr from './locales/fr.json'

const locale = ref(localStorage.getItem('prep.locale') || 'fr')
const catalogs = { fr }

export const loadLocale = async code => {
  if (!catalogs[code]) catalogs[code] = (await import(`./locales/${code}.json`)).default
  locale.value = code
  localStorage.setItem('prep.locale', code)
  document.documentElement.lang = code
}

export const t = (key, params = {}) => {
  const value = key.split('.').reduce((obj, part) => obj?.[part], catalogs[locale.value])
    ?? key.split('.').reduce((obj, part) => obj?.[part], fr)
    ?? key
  return String(value).replace(/\{(\w+)\}/g, (_, name) => params[name] ?? `{${name}}`)
}

export const useI18n = () => ({ locale, t, loadLocale })
```

Avantages : ~40 lignes, aucune dépendance, comportement prévisible.
Limite : pas de pluriels ICU avancés. On peut ajouter une fonction `tp(key, count, params)`.

#### Option 2 — `vue-i18n`

Recommandé si l'on veut :

- pluriels ICU, genres, formats ;
- interpolation complexe ;
- chargement paresseux intégré ;
- outils de traduction.

Coût : ~20–30 Ko minifiés, une dépendance de plus, une syntaxe à apprendre.

**Recommandation** : commencer par le module maison pour le socle, migrer vers `vue-i18n` si les pluriels ou le nombre de langues l'exigent. Ne pas ajouter la dépendance tant que le dictionnaire n'est pas stabilisé.

#### Dates, nombres, tris

- Stockage toujours en **UTC** (`datetime.js` le fait déjà).
- Affichage : `new Intl.DateTimeFormat(locale.value, {...}).format(date)`.
- Nombres et pourcentages : `Intl.NumberFormat`.
- Tris : `localeCompare(b, locale.value, { numeric: true, sensitivity: 'base' })` — remplacer les `'fr'` codés en dur (`ReferentielSante.vue`, `Referentiel.vue`, `Users.vue`, `EvaluationDetail.vue`, `EvaluationActivityPlan.vue`).

#### PDF

- Les libellés passent par `t()`.
- Attention aux **polices** : `jsPDF` avec `helvetica` couvre les accents français (WinAnsi), mais pas toutes les écritures. Si l'on ajoute une langue non latine, il faudra **embarquer une police TTF** (`addFileToVFS` + `addFont`).
- Le PDF doit être généré dans la langue de l'utilisateur, pas dans celle du serveur.

#### CSV

- En-têtes traduits.
- Séparateur et encodage adaptés à la locale (ou documentés).
- Les **valeurs** restent des codes (`OUI`, `NON`, `N/A`, `Valide`) pour l'interopérabilité ; seuls les en-têtes et les libellés d'état sont traduits.

#### API

- Les erreurs doivent renvoyer `{ ok: false, code: 'auth.invalid_credentials', error: 'Identifiants incorrects.' }`.
- Le client traduit `code` ; `error` sert de secours si le code est inconnu.
- Les e-mails (OTP, réinitialisation) doivent avoir un template par locale.

### 2.8 Migration progressive

| Lot | Contenu | Critère d'acceptation |
|---|---|---|
| 0 | Infrastructure `i18n/`, `t()`, `locale`, `<html lang>`, script CI | l'application s'affiche en `fr` sans régression |
| 1 | Coquille : Navbar, Footer, Header, Login, mot de passe, 404 | zéro chaîne française dans ces fichiers |
| 2 | Évaluations : liste, filtres, formulaire, modale | filtres et consolidation inchangés |
| 3 | Référentiel, utilisateurs, remote | messages d'erreur via codes |
| 4 | Détail, PDF, CSV, planning | PDF/CSV traduits, valeurs métier intactes |
| 5 | Dictionnaire métier + écran d'administration + `en` | 100 % des libellés métier ont une traduction `en` ou un fallback explicite |

**Ne pas** traduire les données avant le lot 5. Le lot 5 doit être précédé de la migration des clés (section 2.9).

### 2.9 Migration des clés métier (prérequis)

C'est le chantier le plus lourd, mais il est indispensable.

#### Évaluations

Ajouter des colonnes stables, conserver les colonnes texte pendant la transition :

```sql
alter table evaluations
  add column axe_code     varchar(20)  not null default '',
  add column niveau_code  varchar(30)  not null default '',
  add column province_id  varchar(64)  not null default '',
  add column entite_type  varchar(20)  not null default '',  -- zone_sante | aire_sante | ess | ''
  add column entite_id    varchar(64)  not null default '';
```

Backfill :

- `axe_code` : `Global` → `global`, `Hopitaux`/`Hopital`/`Hôpital préparé` → `hopitaux`, `Rapide` → `rapide` ;
- `niveau_code` : `Niveau Central` → `central`, `DPS` → `dps`, `Zones de santé` → `zone`, `Aire de santé` → `aire`, `Point d'Entrée` → `point_entree`, `ESS` → `ess` ;
- `province_id` : résoudre `provinces.lib = evaluations.province` ;
- `entite_id` : résoudre selon `niveau_code` et `province_id`.

Pendant la transition, écrire **les deux** (code + libellé) et lire le code en priorité. Supprimer les colonnes texte dans une version ultérieure.

#### Autres tables

- `auth_users.province` → `province_id`.
- `piliers.niveau` → `niveau_code`.
- `evaluation_piliers.niveau` → `niveau_code`.
- `menaces.axe` → `axe_code`.
- `evaluations.etat` → `etat_code` (ou garder `Valide`/`Brouillon` comme codes, ce sont déjà des codes stables).
- `auth_users.role` : déjà des codes (`Master`, `Admin`…) ; ne pas les traduire en base, traduire via `ROLE_LABELS`.

#### Compatibilité

- `normalizeAxe()` doit accepter les anciennes et nouvelles valeurs pendant la transition.
- `consolidation.js` doit utiliser les codes, pas les libellés.
- `ess.js` doit exposer `getProvinceById()` et `getProvinceByCode()` en plus de `getProvinces()`.
- `CarteRDC.vue` doit associer `province_id` ou `province_code` aux tracés, pas le libellé.

---

## 3. Sécurité

### 3.1 Tableau des failles

| # | Sévérité | Faille | Emplacement | Impact |
|---|---|---|---|---|
| 1 | **Critique** | `sync/push`, `sync/pull`, `sync/status` sans authentification | `api/index.php:71-84`, `api/engine.php:249-297` | Lecture totale de la base, écriture/écrasement/suppression de n'importe quelle ligne |
| 2 | **Critique** | `admin/export`, `admin/purge` sans authentification | `api/index.php:162-178` | Exfiltration complète ou `TRUNCATE` de toutes les tables |
| 3 | **Critique** | `api/admin.php` public | `api/admin.php` | Interface de purge/export accessible à Internet |
| 4 | **Critique** | Élévation Admin → Master par changement d'e-mail | `api/users.php:194-202` + `api/password.php` | Un Admin change l'e-mail du compte Master, demande un OTP, réinitialise le mot de passe, devient Master |
| 5 | **Critique** | Secrets et artefacts exposés dans la racine web | `api/config.ini`, `api/api.log`, `ignore/core.sql`, `ignore/test_login2.php` | Identifiants MySQL, hash bcrypt, OTP en clair, dump complet, connexion Master automatique |
| 6 | **Élevée** | Comptes par défaut avec mot de passe partagé | `api/auth.php:77-78`, `174-206` | `master@prep-sante.cd` / `Prep@2026`, `admin@…`, `editeur@…`, `observateur@…` |
| 7 | **Élevée** | OTP écrits en clair dans un log web | `api/password.php` (log en cas d'échec `mail()`) | `api.log` contient des codes à 6 chiffres et des e-mails |
| 8 | **Élevée** | Validation métier uniquement côté client | `EvaluationDetail.vue:207-240`, `FormView.vue` | Un push forgé peut valider une évaluation incomplète, modifier un score, changer un état |
| 9 | **Élevée** | Fuite de détails internes dans les erreurs | `api/index.php:194-197` | Messages PDO/SQL, chemins, structure |
| 10 | **Moyenne** | CORS trop large (`null`, LAN, `*.digi-maturity.com`, même hôte) | `api/cors.php:54-74` | Surface d'attaque élargie ; `null` permet à un fichier local d'appeler l'API |
| 11 | **Moyenne** | Données d'évaluation lisibles sans authentification | `c=evaluations&action=validated|consolidation` | Fuite de scores, provinces, entités |
| 12 | **Moyenne** | Absence de limitation de taille/volume sur `sync/push` | `api/engine.php:249+` | DoS mémoire/DB, écritures massives |
| 13 | **Moyenne** | Jeton en `localStorage`, pas de CSP | `authApi.js`, `index.html` | Vol de session en cas de XSS |
| 14 | **Faible** | `api/test_login_cli.php` accessible | `api/test_login_cli.php` | Exécution de `index.php` via le web |
| 15 | **Faible** | Absence d'en-têtes de sécurité | Apache | Clickjacking, sniffing MIME, referrer |
| 16 | **Faible** | `ignore/` dans la racine web | racine du dépôt | Dump SQL, scripts de test, PDF |

### 3.2 Détail des failles critiques

#### 1. Synchronisation sans authentification

`api/index.php` :

```php
if ($_c === 'sync') {
    switch ($_action) {
        case 'push':  $result = $sync->push();  break;
        case 'pull':  $result = $sync->pull();  break;
        case 'status': $result = $sync->status(); break;
    }
}
```

Aucun `Authorization` n'est exigé. `app/src/sync.js` n'envoie d'ailleurs **aucun jeton** (seulement `Accept` / `Content-Type`).

Preuve :

```bash
curl "https://prep-sante.api.digi-maturity.com/index.php?c=sync&action=pull"
# → dump complet des tables
```

Correctif :

1. Protéger les routes dans `index.php` avant le dispatch :

```php
if ($_c === 'sync') {
    $guard = $auth->require();                    // session obligatoire
    if (!$guard['ok']) { $result = $guard; }
    elseif ($_action === 'push') {
        $guard = $auth->require('evaluation.edit');
        $result = $guard['ok'] ? $sync->push() : $guard;
    } elseif ($_action === 'pull') {
        $result = $sync->pull();
    } ...
}
```

2. Ajouter le jeton dans `sync.js` :

```js
import { getToken } from './authApi'
const authHeaders = () => {
  const token = getToken()
  return token ? { Authorization: `Bearer ${token}` } : {}
}
```

3. **Résoudre la collision de démarrage** : aujourd'hui `initialPull()` est appelé après le montage, y compris sans session. Il faut :
   - ne lancer le pull que si `store.isLoggedIn` ;
   - relancer un pull après `login()` ;
   - conserver le référentiel local (fixtures) pour l'écran de connexion.

4. Séparer éventuellement `pull` en deux :
   - `pull/reference` : menaces, piliers, exigences, provinces (lecture seule, peut rester public) ;
   - `pull/data` : évaluations, pièces jointes, utilisateurs (authentifié).

#### 2. Administration sans authentification

`c=admin` expose `export`, `export_evaluations`, `purge`, `purge_evaluations`.
`purge` fait des `TRUNCATE` (`engine.php:464-474`).

Correctif :

```php
} elseif ($_c === 'admin') {
    $guard = $auth->require('remote.view');   // ou 'remote.admin' pour purge
    if (!$guard['ok']) $result = $guard;
    else switch ($_action) { ... }
}
```

Ajouter une permission dédiée :

```php
// roles.php
'remote.export' => ['Master', 'Admin'],
'remote.purge'  => ['Master'],
```

Et vérifier la permission **dans chaque action**, pas seulement à l'entrée.

#### 3. `api/admin.php`

Cette page est un outil de développement resté dans le dossier public. Elle n'a ni session, ni jeton, ni contrôle d'IP.

Correctifs, par ordre de préférence :

1. **Supprimer** la page du dossier web et la remplacer par l'écran SPA `/remote`, qui utilise déjà le jeton Bearer.
2. La déplacer hors racine (`tools/admin.php`) et l'exécuter en CLI.
3. Si elle doit rester : protection Apache (`Require ip`), HTTP Basic, et vérification d'un jeton côté PHP.

#### 4. Élévation Admin → Master par e-mail

`api/users.php:165-221` :

- `users.edit` est accordé à `Admin` ;
- `update()` autorise la modification de `email` ;
- seul le changement de `role` vers `Master`, le blocage et la suppression d'un Master sont interdits ;
- **le changement d'e-mail d'un compte Master n'est pas interdit**.

Scénario :

1. Admin modifie l'e-mail du compte `master@prep-sante.cd` vers `attaquant@example.com`.
2. Admin déclenche `password/request` sur cette adresse.
3. L'OTP part vers l'attaquant.
4. `password/apply` change le mot de passe du compte Master.
5. L'attaquant se connecte en Master.

Correctif :

```php
if (array_key_exists('email', $payload) && $row !== null) {
    if (Roles::isMaster($row['role']) && !Roles::can($actor['role'], 'users.manage.master')) {
        return ['ok' => false, 'error' => 'Seul un compte Master peut modifier l’e-mail d’un compte Master.'];
    }
    // Exiger une ré-authentification récente pour tout changement d'e-mail.
    // Notifier l'ancienne ET la nouvelle adresse.
    // Révoquer toutes les sessions du compte ciblé.
}
```

Mesures complémentaires :

- révoquer les sessions du compte ciblé après changement d'e-mail (`revokeAllFor`) ;
- journaliser l'ancien et le nouveau e-mail ;
- imposer une double validation (e-mail à l'ancienne adresse) ;
- ne jamais permettre à un Admin de modifier un compte de rôle supérieur au sien (règle générale, pas seulement pour `etat`/`role`).

#### 5. Secrets et artefacts exposés

| Fichier | Problème | Correctif |
|---|---|---|
| `api/config.ini` | identifiants MySQL de production versionnés | déplacer hors racine, variables d'environnement, rotation |
| `api/api.log` | OTP en clair, e-mails, erreurs | supprimer, journaliser hors racine, masquer les codes |
| `ignore/core.sql` | dump complet (dont `auth_users` + hash bcrypt) | déplacer hors racine, supprimer du serveur |
| `ignore/test_login2.php` | connexion Master automatique + `var_dump` | supprimer |
| `ignore/test_*.php` | scripts de test exécutables | supprimer ou CLI-only |
| `app/src`, `app/node_modules` | code source et dépendances servis | racine web = `app/dist` + alias `/api` |

Vérifier l'accès :

```bash
curl -I https://prep-urgences.digi-maturity.com/ignore/core.sql
curl -I https://prep-urgences.digi-maturity.com/api/config.ini
curl -I https://prep-urgences.digi-maturity.com/api/api.log
```

Un `200` est une compromission à traiter immédiatement.

#### 6. Comptes par défaut

`SEED_ON_EMPTY = true` et `SEED_PASSWORD = 'Prep@2026'` créent quatre comptes prévisibles sur toute base vide.

Correctifs :

- `SEED_ON_EMPTY = false` en production ;
- création du premier Master via une commande CLI qui génère un mot de passe aléatoire affiché une seule fois ;
- obligation de changer le mot de passe à la première connexion ;
- ne jamais versionner un mot de passe par défaut.

#### 7. OTP dans les logs

Même avec `EXPOSE_CODE_ON_MAIL_FAILURE = false`, le code est écrit dans le log lorsque `mail()` échoue.

Correctif :

```php
$this->log('password: OTP non envoyé à ' . $email . ' (id=' . $otpId . ')');
```

Ne jamais journaliser le code, même en développement. En développement, utiliser un mailbox locale ou un fichier de test hors racine web.

#### 8. Validation métier côté serveur

Aujourd'hui :

- `EvaluationDetail.vue` vérifie `nonTraitees === 0` avant de passer `etat = 'Valide'` ;
- `FormView.vue` vérifie les champs requis ;
- `api/engine.php` accepte n'importe quel `etat`, `score`, `statut`, `cote` dans un push.

Correctifs :

- valider `etat` dans `['Brouillon', 'Valide']` ;
- refuser `Valide` si des exigences liées ont `statut IS NULL` et `cote IS NULL` ;
- recalculer le score côté serveur ou au moins le borner `0..100` ;
- vérifier que l'acteur a `evaluation.validate` pour passer à `Valide` ;
- vérifier que l'acteur a `evaluation.edit` pour modifier une évaluation ;
- journaliser les transitions.

Cela suppose que le push transmette l'identité de l'acteur (jeton) et que le serveur sache à qui appartient l'évaluation. Aujourd'hui, il n'y a **aucune notion de propriétaire** : un Editeur peut modifier l'évaluation d'un autre. C'est un choix à assumer ou à corriger (colonne `owner_id`, `province` de l'utilisateur, etc.).

#### 9. Fuite d'erreurs

`api/index.php:194-197` renvoie `$e->getMessage()` au client.

Correctif :

```php
} catch (Throwable $e) {
    error_log('[api] ' . $e);
    http_response_code(500);
    $result = ['ok' => false, 'code' => 'server.error', 'error' => 'Erreur interne.'];
}
```

### 3.3 Failles de moindre gravité

- **CORS** : en production, n'autoriser que les origines exactes nécessaires. Supprimer `null`, les plages LAN et le joker `*.digi-maturity.com` si possible. Garder ces motifs dans un fichier de développement séparé.
- **En-têtes** : ajouter `Content-Security-Policy`, `Strict-Transport-Security`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy`.
- **Taille des requêtes** : limiter `Content-Length`, le nombre de lignes par table et la taille d'un champ.
- **Sessions** : vérifier la rotation du jeton, la révocation après changement de mot de passe et la durée de vie (8 h).
- **`test_login_cli.php`** : ajouter `if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }` ou supprimer.
- **Sauvegardes** : chiffrer les exports, les stocker hors racine web, limiter leur durée de conservation.
- **Journal d'audit** : ajouter une table `audit_log` pour les actions sensibles (purge, export, changement de rôle, validation).

---

## 4. Bugs et incohérences fonctionnelles

| # | Fichier | Constat | Correctif |
|---|---|---|---|
| 1 | `components/evaluations/Filtre.vue:19` | « Toutes les niveaux » | « Tous les niveaux » |
| 2 | `components/evaluations/Filtre.vue:114` | `EntiteDisabled` teste `['Provinces']`, valeur qui n'existe jamais dans `niveau` | tester `['Niveau Central', 'DPS']` ou les codes |
| 3 | `components/evaluations/Filtre.vue:73-88` | props `axeFilter` et constante `axes` inutilisées | supprimer ou brancher |
| 4 | `pages/Evaluations.vue:83` | `currentAxe = store.STATES.axe || 'Global'` impose toujours un axe | ajouter une option « Tous les axes » ou retirer ce filtre |
| 5 | `pages/Evaluations.vue:116` | chargement uniquement au montage ; pas de réaction au pull | `liveQuery` Dexie ou écoute de `dataRevision` |
| 6 | `components/evaluations/FormView.vue:200-310` | création non transactionnelle : une évaluation peut rester sans piliers/exigences si `bulkAdd` échoue | `db.transaction('rw', [...], async () => { ... })` |
| 7 | `FormView.vue:293` | `await syncNow()` dans le submit peut bloquer jusqu'à 45 s | lancer la synchro sans attendre, ou timeout court |
| 8 | `FormView.vue:204,306` | `alert()` bloquant + `error.message` brut | composant de notification + message traduit |
| 9 | `pages/EvaluationDetail.vue:197,203,213,235,238` | `alert()` pour tous les retours | idem |
| 10 | `components/evaluation-detail/Sidebar.vue:9-14` | badge `Partiel` et commentaire figés quel que soit le score | calculer le statut comme `NiveauPrep.vue` |
| 11 | `components/home-page/Evolution.vue` | graphique de démonstration statique, données non issues de la base | supprimer ou alimenter par les évaluations |
| 12 | `components/Header.vue:4` | « evaluations » sans accent | corriger + i18n |
| 13 | `components/home-page/Indicateurs.vue:6` | « Total evaluations » | « Total évaluations » + i18n |
| 14 | `components/evaluation-detail/StatutToggle.vue:1` | `aria-label="Reponse E01"` figé pour toutes les exigences | utiliser le code de l'exigence |
| 15 | `index.html:2` | `lang="en"` | `lang="fr"` puis dynamique |
| 16 | `store.js:15` | `FALLBACK_PROVINCES` contient `Niveau Central`, qui n'est pas une province | séparer le niveau national des provinces |
| 17 | `components/Navbar.vue:12-19` | sélecteur de langue non fonctionnel | brancher sur `loadLocale()` ou masquer |
| 18 | `pages/Evaluations.vue:25-27` | `Brouillon` → « En cours » ; tout autre état → « En cours » | mapping explicite + fallback |
| 19 | `pages/EvaluationDetail.vue:255-264` | `reportStatut` duplique la logique de `completion.js` | factoriser |
| 20 | `pages/ReferentielSante.vue:389` | tri `localeCompare('fr')` | utiliser la locale courante |
| 21 | `pages/Users.vue:43` | tri `localeCompare('fr')` | idem |
| 22 | `pages/EvaluationActivityPlan.vue:27` | tri `localeCompare('fr')` | idem |
| 23 | `pages/EvaluationDetail.vue:23` | tri `localeCompare('fr')` | idem |
| 24 | `components/Modal.vue:50` | `modal-open` sans compensation de scrollbar | ajouter `padding-right` calculé |
| 25 | `pages/Evaluations.vue:21` et `FormView.vue:172` | normalisation d'axe locale et divergente (`Hopitaux` vs `Hopital`) | centrale de codes d'axe |
| 26 | `pages/Referentiel.vue:38` | `axes = ['Global', 'Hopitaux', 'Rapide']` dupliqué | source unique |
| 27 | `api/engine.php:368-391` | `etat = 'Valide'` en dur dans le SQL | constante partagée |
| 28 | `api/auth.php:181-184` | provinces `Nord-Kivu`, `Kongo Central`, `Haut-Katanga` avec tirets, alors que le seed utilise `Nord Kivu`, `Kongo Central`, `Haut Katanga` | aligner les libellés ou utiliser des `province_id` |

---

## 5. Collisions avec l'architecture existante

### 5.1 Collisions i18n

| Collision | Où | Effet | Solution |
|---|---|---|---|
| Libellé utilisé comme clé | `evaluations.province`, `niveau`, `entite`, `axe` | duplication d'identités, filtres cassés | codes stables + `*_id` |
| `menace.axe` = `Hopital` vs `Hopitaux` | fixtures, `FormView.normalizeAxe`, `Evaluations.normalizeAxe` | évaluations invisibles selon l'axe | `axe_code` |
| `ess.js` résout par `lib` | `resolveProvince`, `resolveZone`, `resolveAire` | traduction = référentiel introuvable | résolution par `id` |
| Carte RDC par nom | `RDC_PROVINCES[].name` | province traduite = zone grise | associer `province_code` |
| Consolidation par libellés | `consolidation.js:20-26` | deux versions traduites = deux évaluations | codes |
| `etat='Valide'` en SQL | `engine.php:381,391` | état traduit = plus de consolidation | `etat_code` |
| `Roles::states()` et `ROLE_LABELS` | `roles.php`, `auth.js` | rôle traduit = permissions cassées | garder les codes |
| `statut` `OUI/NON/''` | `completion.js`, `EvaluationDetail` | statut traduit = calculs faux | garder les codes |
| Seed français uniquement | `seed.json`, fixtures | pas de `en`/`es` au premier démarrage | seed multilingue ou dictionnaire initial |
| Recherche plein texte | `Evaluations.vue:100-111` | cherche les libellés affichés | chercher codes + traductions |
| `localeCompare('fr')` | 5 fichiers | tri incohérent | locale courante |
| PDF `helvetica` | `EvaluationDetail.vue` | caractères non latins manquants | police embarquée |
| CSV `;` + BOM | `EvaluationActivityPlan.vue` | mauvais séparateur selon Excel | locale |

### 5.2 Collisions de synchronisation

Ajouter `translations` ne suffit pas : il faut l'inscrire partout.

| Fichier | Modification |
|---|---|
| `app/src/db.js` | `db.version(9).stores({ translations: ... })`, hooks d'audit |
| `app/src/sync.js` | `AUDIT_TABLES`, `REFERENCE_PULL`, éventuellement `LOCAL_ONLY` |
| `app/src/backup.js` | ordre d'import (avant les entités ? après ?), validation des clés |
| `app/src/pages/Remote.vue` | compteurs, export/import |
| `api/engine.php` | `schemas()['translations']`, `pull()` liste, `purge()` |
| `api/index.php` | route `translations` si CRUD dédié (ou passer par `sync/push`) |
| `api/roles.php` | permission `dictionary.edit`, `dictionary.publish` |

**Ordre de synchronisation** : `translations` référence des entités. En cas de pull, charger les entités avant les traductions. En cas de push, envoyer les entités avant les traductions. Sinon, une traduction peut arriver avant sa cible (mais ce n'est pas bloquant si la résolution est tolérante).

### 5.3 Collisions de sécurité avec l'architecture hors ligne

Le point le plus délicat : **l'application est offline-first et synchronise avant/indépendamment de la connexion**.

Aujourd'hui :

```
boot() → données locales → mount → initialPull()   (sans session)
login() → pas de pull immédiat
scheduler → push + pull toutes les 120 s          (sans jeton)
```

Si l'on exige un jeton :

1. `initialPull()` doit être conditionné à `store.isLoggedIn`.
2. `login()` doit déclencher `initialPull()` puis le scheduler.
3. Le scheduler doit s'arrêter sur `logout()` et sur `401`.
4. Les données déjà en cache local restent lisibles hors ligne — c'est voulu.
5. Un terminal partagé doit purger le cache local à la déconnexion (ou chiffrer IndexedDB), sinon un utilisateur suivant voit les données du précédent.

C'est une décision d'architecture à valider :

- **Option A** : sync authentifiée, cache local par utilisateur, purge à la déconnexion.
- **Option B** : sync authentifiée, cache local partagé (terminal dédié), mais aucune donnée sensible hors ligne.
- **Option C** : lecture de référence publique, écriture authentifiée, évaluations chiffrées localement.

Recommandation : **Option A** pour les postes nomades, **Option B** pour les postes fixes d'un bureau provincial.

---

## 6. Plan d'action

### Phase 0 — Immédiat (sécurité, 1–3 jours)

1. Protéger `sync/*` et `admin/*` par `AuthApi::require()`.
2. Ajouter le jeton dans `sync.js`.
3. Désactiver `api/admin.php` (rename ou `.htaccess` deny).
4. Bloquer la modification d'e-mail des comptes Master par un Admin ; révoquer les sessions.
5. Retirer `ignore/`, `api/config.ini`, `api/api.log` de la racine web ; rotation des identifiants.
6. `SEED_ON_EMPTY = false` ; supprimer les comptes par défaut.
7. Ne plus journaliser les OTP.
8. Tester avec `curl` : `sync/pull`, `admin/purge`, `config.ini`, `api.log`, `core.sql`.

### Phase 1 — Stabilisation (1 semaine)

1. Erreurs API génériques + codes.
2. Validation serveur des évaluations (état, score, complétude, permission).
3. Limites de taille et de débit sur `sync/push`.
4. CORS de production resserré.
5. En-têtes de sécurité.
6. Corriger les bugs 1–5, 10–16 de la section 4.

### Phase 2 — Socle i18n (1–2 semaines)

1. Module `i18n`, `fr.json`, `t()`, `<html lang>`.
2. Migration de la coquille (Navbar, Footer, Header, Login, mot de passe, 404).
3. Script CI de parité.
4. Écran d'administration du dictionnaire (lecture seule d'abord).

### Phase 3 — Dictionnaire métier (2–4 semaines)

1. Migration des clés : `axe_code`, `niveau_code`, `province_id`, `entite_id`, `province_id` utilisateur.
2. Backfill + double écriture + feature flag.
3. Table `translations` (Dexie + MySQL + sync + backup).
4. Écran de gestion, import/export, workflow.
5. Seed `en`/`es` pour les menaces/piliers/exigences/provinces.

### Phase 4 — Finition (1 semaine)

1. PDF et CSV traduits.
2. Messages API traduits par code.
3. Deuxième langue complète (`en`), puis `es`.
4. Tests : filtres, consolidation, carte, export, PDF, hors ligne.
5. Documentation utilisateur et guide de traduction.

---

## 7. Décisions à prendre

1. **Langues cibles** : `fr`, `en`, `es` ? Une seule langue à la fois ou sélecteur persistant ?
2. **Langue par défaut** : `fr` pour tous, ou négociation navigateur ?
3. **Qui traduit** : équipe interne, traducteurs externes, prestataire ? Cela détermine le workflow et l'outil.
4. **Les noms propres** (provinces, zones, ESS) doivent-ils être traduits ou translittérés ? Une province congolaise a souvent un nom officiel français ; l'anglais peut garder le nom local.
5. **Le référentiel** doit-il être éditable dans plusieurs langues dès le départ, ou seulement les menaces/piliers/exigences ?
6. **Le cache local** doit-il être purgé à la déconnexion (poste partagé) ?
7. **La synchronisation** doit-elle être autorisée hors ligne pour un utilisateur non connecté (référentiel seul) ?
8. **Le PDF** doit-il être dans la langue de l'utilisateur ou dans une langue officielle fixe ?

---

## 8. Fichiers à modifier (vue synthétique)

### i18n

- `app/src/i18n/index.js` (nouveau)
- `app/src/i18n/locales/fr.json`, `en.json`, `es.json` (nouveaux)
- `app/src/i18n/entity.js` (résolution métier, cache)
- `app/src/main.js` (initialisation, `<html lang>`)
- `app/src/components/Navbar.vue` (sélecteur fonctionnel)
- `app/index.html` (`lang`)
- `app/src/db.js` (table `translations`)
- `app/src/sync.js` (`AUDIT_TABLES`, `REFERENCE_PULL`)
- `app/src/backup.js` (ordre d'import)
- `api/engine.php` (schéma, pull, purge)
- `api/roles.php` (permissions dictionnaire)
- `app/src/pages/Dictionary.vue` (nouveau)
- `app/src/route.js` (route `/dictionnaire`)
- `scripts/i18n-check.mjs` (nouveau)

### Sécurité

- `api/index.php` (guards)
- `api/engine.php` (validation, limites)
- `api/users.php` (e-mail Master)
- `api/auth.php` (seed, logs)
- `api/password.php` (logs OTP)
- `api/cors.php` (origines)
- `api/.htaccess` (déjà partiel)
- `.htaccess` racine (nouveau, deny `ignore`, `app/src`, `*.sql`, `*.log`)
- `app/src/sync.js` (jeton)
- `app/src/boot.js` (pull conditionnel)
- `app/src/store.js` (déclenchement après login)
- `api/config.ini` → hors racine + rotation
- `ignore/` → hors racine

### Bugs

- `app/src/components/evaluations/Filtre.vue`
- `app/src/pages/Evaluations.vue`
- `app/src/components/evaluations/FormView.vue`
- `app/src/pages/EvaluationDetail.vue`
- `app/src/components/evaluation-detail/Sidebar.vue`
- `app/src/components/home-page/Evolution.vue`
- `app/src/components/Header.vue`
- `app/src/components/home-page/Indicateurs.vue`
- `app/src/components/evaluation-detail/StatutToggle.vue`
- `app/src/store.js`
- `app/src/pages/ReferentielSante.vue`, `Users.vue`, `EvaluationActivityPlan.vue`

---

## 9. Conclusion

L'application est **déjà** à moitié internationalisable : les données métier viennent de la base et des fixtures, et les écrans sont largement pilotés par les données. Ce qui bloque, ce n'est pas l'absence de traductions, c'est **l'usage des libellés comme clés**.

La bonne séquence est donc :

1. **Sécuriser** (les failles critiques sont exploitables aujourd'hui, sans authentification).
2. **Stabiliser les codes** (`axe_code`, `niveau_code`, `province_id`, `entite_id`).
3. **Extraire l'interface** dans un catalogue statique.
4. **Ajouter le dictionnaire métier** dans une table synchronisée.
5. **Ouvrir une deuxième langue** seulement après les étapes 2 et 3.

Traduire l'interface avant de stabiliser les codes produirait une application qui affiche « North Kivu » mais ne retrouve plus ses évaluations, sa carte, ni ses consolidations. C'est le principal risque à éviter.
