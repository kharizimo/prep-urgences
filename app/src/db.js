import Dexie from 'dexie';
import seedFixture from './fixture/seed.json';

const fixtures = Object.values(import.meta.glob('./fixture/menaces/*.json', {
    eager: true,
    import: 'default'
}));

// Niveaux des piliers de la menace MVE de l'axe Rapide. Un pilier dont le
// niveau est vide (ou absent) est proposé à tous les niveaux d'évaluation.
const MVE_RAPIDE_MENACE_ID = '00000000-0000-0009-0000-000000000000';
const MVE_RAPIDE_NIVEAUX = {
    P01: '',
    P02: 'Aire de santé',
    P03: 'ESS',
    P04: 'Zones de santé',
    P05: 'DPS',
    P06: "Point d'Entrée",
    P07: 'Niveau Central'
};

const niveauPilierMveRapide = pilier => {
    if (String(pilier.menace_id) !== MVE_RAPIDE_MENACE_ID) return undefined;
    if (MVE_RAPIDE_NIVEAUX[pilier.code] !== undefined) return MVE_RAPIDE_NIVEAUX[pilier.code];
    const lib = String(pilier.lib ?? '');
    const modules = {
        'Module T': '',
        'Module C': 'Aire de santé',
        'Module F': 'ESS',
        'Module B': 'Zones de santé',
        'Module D': 'DPS',
        'Module P': "Point d'Entrée",
        'Module DSE': 'Niveau Central'
    };
    const module = Object.keys(modules)
        .sort((a, b) => b.length - a.length)
        .find(name => lib.startsWith(name));
    return module === undefined ? undefined : modules[module];
};

const db = new Dexie('prep-urgences-2809');

// ---------------------------------------------------------------
// AUDIT + SYNCHRONISATION — règles centralisées appliquées à TOUTES
// les tables via les hooks Dexie natifs (creating/updating).
//
//  create_at  : datetime GMT (UTC) à l'insertion
//  update_at  : datetime GMT (UTC) à l'insertion ET à chaque modification
//  sync_status: 'pending_insert' (nouvel enregistrement jamais transmis)
//             | 'pending_update' (enregistrement existant modifié)
//             | 'synced' (déjà transmis/confirmé par l'API)
//  deleted    : SOFT-DELETE — true = à supprimer côté serveur.
//               Les suppressions sont TOUJOURS logiques, jamais physiques.
// ---------------------------------------------------------------
const nowUTC = () => new Date().toISOString().slice(0, 19) + 'Z';

// Nouvel enregistrement : plein INSERT à transmettre.
// NB : un sync_status FOURNI explicitement (champ synchronisation présent)
// est respecté (fixtures 'pending_update', pull 'synced') — même règle que
// la mise à jour plus bas : on ne force 'pending_insert' que si le champ
// est absent. Sans ce respect, l'injection du seed ne pourrait pas poser
// 'pending_update' sans repasser sur toute la collection (interdit dans
// une transaction d'upgrade Dexie).
const stampOnCreate = obj => {
    obj.create_at ??= nowUTC();
    // `update_at` FOURNI (import d'une ligne serveur par le pull) est
    // conservé : le réécrire avec l'heure locale faisait diverger les
    // horodatages client/serveur et le pull réappliquait les mêmes lignes
    // à chaque cycle (churn infini + update_at qui avance tout seul).
    obj.update_at ??= nowUTC();
    obj.sync_status = obj.sync_status === undefined || obj.sync_status === null ? 'pending_insert' : obj.sync_status;
    obj.deleted = obj.deleted === true;
    return obj;
};

// Marqueur interne (jamais persisté) : une mise à jour purement technique
// (confirmation serveur, fusion du pull) ne doit modifier ni `update_at`
// ni le statut de synchronisation au-delà de ce qui est explicitement posé.
// Le hook retire ce champ avant l'écriture.
const SYNC_ONLY = '__sync_only';

// Mise à jour : on reste 'pending_insert' tant que jamais envoyé
// (l'API fera un INSERT complet), sinon on passe en 'pending_update'.
// NB : si l'update pose lui-même sync_status (ex. confirmation serveur
// 'synced' par markSynced), ce statut explicite est respecté.
const stampOnUpdate = (obj, modifications) => {
    const syncOnly = modifications[SYNC_ONLY] === true;
    delete modifications[SYNC_ONLY];
    if (syncOnly) return modifications;
    if (!modifications.update_at) modifications.update_at = nowUTC();
    if (!('sync_status' in modifications) && obj.sync_status !== 'pending_insert') modifications.sync_status = 'pending_update';
    // Ne force `deleted=false` QUE si l'update le mentionne explicitement :
    // une édition sans rapport avec la suppression ne doit PAS ressusciter
    // une ligne en soft-delete (tombstone) — c'était une faille qui faisait
    // réapparaître des lignes effacées rapatriées par le pull.
    if ('deleted' in modifications && modifications.deleted !== true) modifications.deleted = false;
    return modifications;
};

const auditables = [
    'provinces', 'zones_sante', 'aires_sante', 'ess',
    'menaces', 'piliers', 'exigences', 'questions',
    'evaluations', 'evaluation_piliers', 'evaluation_exigences', 'evaluation_questions',
    'users'
];

// Ne déclarer QUE la clé primaire et les champs utilisés dans des requêtes
// (.where, .equals, .orderBy, .filter). Les champs d'audit servent aux .where
// de la synchro (sync_status, deleted).
db.version(1).stores({
    menaces: 'id, lib, groupe, axe,create_at,update_at,sync_status,deleted',
    piliers: 'id, lib, menace_id,niveau,create_at,update_at,sync_status,deleted',
    exigences: 'id, lib, pilier_id,create_at,update_at,sync_status,deleted',
    evaluations: 'id, create_at, axe, menace_id, menace_lib, niveau, province, entite, periode,participants,commentaires,etat,is_current,update_at,sync_status,deleted',
    evaluation_piliers: 'id, evaluation_id, pilier_id, code, score,create_at,update_at,sync_status,deleted',
    evaluation_exigences: 'id, evaluation_pilier_id, exigence_id, code, lib, statut, cote, argument,create_at,update_at,sync_status,deleted',
    ess:'id++,province,zone_sante,aire_sante,ess'
}).upgrade(transaction => {
    // Enregistrements antérieurs au champ 'deleted' : on initialise.
    return transaction.table('evaluation_exigences').toCollection().modify(exigence => {
        exigence.cote ??= null;
        exigence.argument ??= '';
    });
});

// Supprime TOUJOURS logiquement (soft-delete) : on passe deleted=true et
// sync_status='pending_update' ; l'API transmettra la suppression au serveur.
// NB : jamais de db.*.delete() physique dans le code applicatif.
const softDelete = async (table, id, extra = {}) => {
    const key = await db.table(table).update(id, {
        deleted: true,
        sync_status: 'pending_update',
        update_at: nowUTC(),
        ...extra
    });
    return key;
};

// Version de réinitialisation de la base locale : lorsque cette clé change,
// loadLocalData() vide une seule fois les tables locales d'IndexedDB pour
// repartir proprement à partir du serveur (`api/db/seed.sql`) et du seed sanitaire.
const LOCAL_RESET_KEY = 'prep-urgences.localResetVersion';
const LOCAL_RESET_VERSION = '2026-12-12-seed-sql-v1';

// Le référentiel (menaces, piliers, exigences, questions) provient désormais
// du serveur (`api/db/seed.sql`) via `initialPull()` : on ne réinjecte plus
// les anciennes fixtures JSON avec d'autres UUIDs.
const loadFixtures = async () => {};

// ---------------------------------------------------------------
// FIXTURES HIÉRARCHIQUES — provinces → zones de santé → aires de
// santé → établissements de santé, chargées depuis seed.json.
//   * Le coeur (provinces + zones) est chargé au démarrage : il est
//     léger et nécessaire aux listes de premier niveau.
//   * Les détails (aires + ESS) sont chargés en arrière-plan après le
//     montage, puis attendus par les écrans qui les utilisent : écrire
//     ~32 000 lignes IndexedDB au démarrage retardait fortement la page.
//   Toutes les tables sont branchées sur les hooks d'audit (comme
//   menaces/piliers/exigences) : le hook respecte le sync_status
//   explicite posé ici, la fixture reste donc en 'pending_update' et
//   non 'pending_insert'.
//   Idempotent : on ne recharge QUE les tables vides. Une base neuve,
//   une ancienne base "ess hiérarchie texte" (v6) ou une restauration
//   repartent donc d'une hiérarchie propre.
//   NB : une fois rechargées, les éventuelles mises à jour de
//   l'utilisateur sont conservées (jamais d'écrasement), les nouvelles
//   venant du serveur via le pull.
// ---------------------------------------------------------------
// Les hooks d'audit respectent le sync_status explicite posé ici
// ('pending_update'), comme menaces : données de référence à transmettre au
// serveur dès le premier push.
const stampSeedRows = now => rows => rows.map(row => ({
    ...row,
    create_at: row.create_at || now,
    update_at: row.update_at || now,
    sync_status: 'pending_update',
    sync_date: row.sync_date || nowUTC(),
    deleted: false
}));

// Coeur de la hiérarchie : 26 provinces + 519 zones, très rapide.
// Les tables volumineuses (9 691 aires, 22 865 ESS) sont chargées APRÈS le
// montage de l'application (voir loadSeedAires / loadSeedEss) :
// sur un premier démarrage elles représentent ~1 min d'écritures IndexedDB
// sur un poste lent, ce qui retardait inutilement l'affichage de la page.
const loadSeedCore = async transaction => {
    const count = name => transaction.table(name).count();
    const [provinces, zones] = await Promise.all(
        ['provinces', 'zones_sante'].map(count)
    );
    if (provinces > 0 && zones > 0) return;

    // Base ancienne ou incomplète : on repart d'une hiérarchie propre.
    // On vide aussi les détails pour ne pas mélanger deux formats ; ils
    // seront rechargés en arrière-plan juste après le démarrage.
    await transaction.table('provinces').clear();
    await transaction.table('zones_sante').clear();
    await transaction.table('aires_sante').clear();
    await transaction.table('ess').clear();

    const stamp = stampSeedRows(nowUTC());
    await transaction.table('provinces').bulkPut(stamp(seedFixture.province));
    await transaction.table('zones_sante').bulkPut(stamp(seedFixture.zone_sante));
};

const loadSeedAires = async transaction => {
    const count = await transaction.table('aires_sante').count();
    if (count > 0) return;
    const stamp = stampSeedRows(nowUTC());
    await transaction.table('aires_sante').clear();
    await transaction.table('aires_sante').bulkPut(stamp(seedFixture.aire_sante));
};

const loadSeedEss = async transaction => {
    const count = await transaction.table('ess').count();
    if (count > 0) return;
    const now = nowUTC();
    const rows = seedFixture.ess.map(row => ({
        ...row,
        create_at: row.create_at || now,
        update_at: row.update_at || now,
        sync_status: 'pending_update',
        deleted: false
    }));
    await transaction.table('ess').clear();
    await transaction.table('ess').bulkPut(rows);
};

// Chargements lourds, déclenchés en arrière-plan et attendus uniquement par
// les écrans qui en ont réellement besoin (formulaire, référentiel sanitaire,
// export complet).
let airesLoad = null;
let essLoad = null;

export const ensureAiresLoaded = () => {
    if (!airesLoad) {
        airesLoad = db.transaction('rw', db.aires_sante, tx => loadSeedAires(tx))
            .catch(err => { airesLoad = null; throw err; });
    }
    return airesLoad;
};

export const ensureEssLoaded = () => {
    if (!essLoad) {
        essLoad = db.transaction('rw', db.ess, tx => loadSeedEss(tx))
            .catch(err => { essLoad = null; throw err; });
    }
    return essLoad;
};

export const ensureHierarchyDetails = () =>
    Promise.all([ensureAiresLoaded(), ensureEssLoaded()]);

// ---------------------------------------------------------------
// NORMALISATION des champs d'audit pour les données existantes
// (enregistrements "legacy" éventuellement créés sans ces champs).
//   Ne modifie QUE les lignes incomplètes : les lignes déjà conformes
//   ne sont PAS touchées (aucun update_at / sync_status induit).
//   Couvre les tables d'évaluation au démarrage (menu référentiel +
//   évaluations) avec le même traitement que les fixtures.
//
//   "ess" en est EXCLUE : la table compte ~22 865 lignes et le seed
//   comme le pull y écrivent toujours les quatre champs d'audit, il
//   n'y a donc aucune ligne « legacy » à réparer. Le balayer à chaque
//   démarrage coûterait 22 865 lectures pour n'écrire rien. Elle
//   reste en revanche branchée sur les hooks d'audit (voir
//   `auditables`) : c'est ce qui fait qu'un ESS créé ou modifié
//   depuis l'écran « Paramètres » est bien transmis au serveur.
// ---------------------------------------------------------------
const SANS_LEGACY = ['ess'];

const ensureSyncFields = async transaction => {
    const t0 = performance.now();
    const now = nowUTC();
    for (const name of auditables) {
        if (SANS_LEGACY.includes(name)) continue;
        await transaction.table(name).toCollection().modify(row => {
            const missing = row.create_at == null || row.update_at == null || row.sync_status == null || row.deleted == null;
            // `false` = Dexie ignore cette ligne. Un simple `return` laissait
            // le hook 'updating' poser update_at sur TOUTE la collection :
            // chaque démarrage réécrivait des milliers de lignes et les
            // remettait en attente de synchronisation.
            if (!missing) return false;
            if (row.create_at == null) row.create_at = now;
            if (row.update_at == null) row.update_at = now;
            if (row.sync_status == null) row.sync_status = 'pending_update';
            if (row.deleted == null) row.deleted = false;
        });
    }
    console.log(`[ensure] done ${(performance.now() - t0).toFixed(0)}ms`);
};

// Charge aussi les fixtures dans les bases déjà créées.
db.version(4).stores({}).upgrade(loadFixtures);

// V5 : la table `ess` accepte les champs de synchronisation
// (index créés au passage). Le contenu est chargé en V7 depuis
// seed.json (hierarchie tables + colonnes *_id).
db.version(5).stores({
    ess: 'id++,province,zone_sante,aire_sante,ess,nature,create_at,update_at,sync_status,deleted'
});

db.on('populate', loadFixtures);

// V6 : table `users` (gestion des comptes locaux). Le champ `mot_de_passe`
// stocke { salt, hash } (SHA-256 salé, voir src/auth.js) — jamais en clair.
// NB : les comptes sont LOCAUX (pas de synchronisation serveur).
db.version(6).stores({
    users: 'id, nom, email, province, etat, role, create_at, update_at, sync_status, deleted'
});

// V7 : hiérarchie sanitaire extraite de l'ESS. La clé primaire de "ess"
// reste `id++` (Dexie ne permet pas de changer une clé primaire) mais les
// valeurs UUID du seed y sont acceptées (déjà le cas en prod). Les colonnes
// texte de l'ancien référentiel sont abandonnées au profit de *_id.
db.version(7).stores({
    provinces: 'id, lib, create_at, update_at, sync_status, deleted',
    zones_sante: 'id, lib, province_id, create_at, update_at, sync_status, deleted',
    aires_sante: 'id, lib, province_id, zone_sante_id, create_at, update_at, sync_status, deleted',
    ess: 'id++,province_id,zone_sante_id,aire_sante_id,nature,create_at,update_at,sync_status,deleted'
}).upgrade(transaction => loadSeedCore(transaction));

// V8 : champ `niveau` sur les piliers et les piliers d'évaluation.
//   - valeur par défaut : '' (le pilier reste proposé à tous les niveaux) ;
//   - les piliers MVE de l'axe Rapide reçoivent leur niveau respectif ;
//   - les piliers d'évaluation existants reprennent le niveau du pilier source.
const migrateNiveaux = async transaction => {
    const piliersTable = transaction.table('piliers');
    await piliersTable.toCollection().modify(pilier => {
        const niveauMve = niveauPilierMveRapide(pilier);
        pilier.niveau = niveauMve !== undefined ? niveauMve : (pilier.niveau ?? '');
    });

    const niveauParPilier = Object.fromEntries(
        (await piliersTable.toArray()).map(pilier => [pilier.id, pilier.niveau ?? ''])
    );
    await transaction.table('evaluation_piliers').toCollection().modify(pilier => {
        if (pilier.niveau == null || pilier.niveau === '') {
            pilier.niveau = niveauParPilier[pilier.pilier_id] ?? '';
        }
    });
};

db.version(8).stores({
    piliers: 'id, lib, menace_id,niveau,create_at,update_at,sync_status,deleted',
    evaluation_piliers: 'id, evaluation_id, pilier_id, code, niveau, score,create_at,update_at,sync_status,deleted'
}).upgrade(migrateNiveaux);

// V9/V10/V11 : questions du référentiel (rattachées à une exigence) et réponses
// de ces questions pour chaque exigence évaluée.
//   questions            : id, lib, exigence_id (ID de `exigences`)
//   evaluation_questions : id, lib, statut (booléen), exigence_id (ID de `evaluation_exigences`).
// NB : `statut` n'est PAS indexé : IndexedDB n'accepte pas les booléens
// comme clé d'index.
const migrateEvaluationQuestionsExigenceId = async transaction => {
    const questionsTable = transaction.table('questions');
    await questionsTable.toCollection().modify(q => {
        delete q.code;
    });

    const evalQuestionsTable = transaction.table('evaluation_questions');
    const rows = await evalQuestionsTable.toArray();
    if (!rows.length) return;

    const evalExigences = await transaction.table('evaluation_exigences').toArray();
    const evalPiliers = await transaction.table('evaluation_piliers').toArray();
    const evalIdByPilierId = Object.fromEntries(evalPiliers.map(p => [String(p.id), String(p.evaluation_id)]));
    const evalExigenceIdSet = new Set(evalExigences.map(ee => String(ee.id)));
    const evalExigenceByEvalAndRef = new Map();
    for (const ee of evalExigences) {
        const evalId = evalIdByPilierId[String(ee.evaluation_pilier_id)];
        if (evalId && ee.exigence_id) {
            evalExigenceByEvalAndRef.set(`${evalId}|${ee.exigence_id}`, String(ee.id));
        }
    }

    await evalQuestionsTable.toCollection().modify(q => {
        if (!evalExigenceIdSet.has(String(q.exigence_id)) && q.evaluation_id && q.exigence_id) {
            const mapped = evalExigenceByEvalAndRef.get(`${q.evaluation_id}|${q.exigence_id}`);
            if (mapped) q.exigence_id = mapped;
        }
        delete q.evaluation_id;
        delete q.code;
    });
};

db.version(9).stores({
    questions: 'id, exigence_id, create_at, update_at, sync_status, deleted',
    evaluation_questions: 'id, exigence_id, create_at, update_at, sync_status, deleted'
}).upgrade(migrateEvaluationQuestionsExigenceId);

db.version(10).stores({
    questions: 'id, exigence_id, create_at, update_at, sync_status, deleted',
    evaluation_questions: 'id, exigence_id, create_at, update_at, sync_status, deleted'
}).upgrade(migrateEvaluationQuestionsExigenceId);

db.version(11).stores({
    questions: 'id, exigence_id, create_at, update_at, sync_status, deleted',
    evaluation_questions: 'id, exigence_id, create_at, update_at, sync_status, deleted'
}).upgrade(migrateEvaluationQuestionsExigenceId);

// V12 : purge des tables locales IndexedDB pour repartir proprement à partir
// des données `seed.sql` du serveur.
const resetLocalTablesForSeed = async transaction => {
    for (const name of [
        'menaces', 'piliers', 'exigences', 'questions',
        'evaluations', 'evaluation_piliers', 'evaluation_exigences', 'evaluation_questions',
        'provinces', 'zones_sante', 'aires_sante', 'ess'
    ]) {
        await transaction.table(name).clear();
    }
};

db.version(12).stores({
    questions: 'id, exigence_id, create_at, update_at, sync_status, deleted',
    evaluation_questions: 'id, exigence_id, create_at, update_at, sync_status, deleted'
}).upgrade(resetLocalTablesForSeed);

export const ensureLocalReset = async transaction => {
    try {
        if (localStorage.getItem(LOCAL_RESET_KEY) === LOCAL_RESET_VERSION) return;
        await resetLocalTablesForSeed(transaction);
        localStorage.setItem(LOCAL_RESET_KEY, LOCAL_RESET_VERSION);
    } catch {
        // stockage indisponible : la migration V12 a déjà vidé les tables
    }
};

// Branche les hooks d'audit sur une table.
// IMPORTANT : à faire APRÈS db.version(...).stores(...) car db.table(nom)
// lance InvalidTableError ("Table menaces does not exist") tant que le
// schéma (db._allTables) n'est pas encore déclaré (Dexie 4).
const withAudit = table => {
    table.hook('creating', (_, obj) => stampOnCreate(obj));
    table.hook('updating', (modifications, _, obj) => stampOnUpdate(obj, modifications));
    return table;
};

auditables.forEach(name => withAudit(db.table(name)));

export { db, softDelete, nowUTC, loadSeedCore, loadFixtures, ensureSyncFields, SYNC_ONLY };
