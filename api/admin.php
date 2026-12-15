<?php
// Page d'administration "Remote" — opère directement sur la base MySQL.
// Les actions appellent les mêmes endpoints JSON que l'application :
//   index.php?c=admin&action=export|export_evaluations|purge|purge_evaluations
$self = basename(__FILE__);
?>
<!doctype html>
<html lang="fr">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Remote — Admin serveur</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <style>
      body { background: #f4f6fb; }
      .card { border: 0; box-shadow: 0 1px 3px rgba(20,30,60,.12); }
      .op-icon { font-size: 1.9rem; }
      .result-ok { color: #198754; }
      .result-err { color: #dc3545; }
      pre.res { white-space: pre-wrap; font-size: .8rem; }
    </style>
  </head>
  <body>
    <nav class="navbar navbar-expand-lg navbar-light bg-white shadow-sm mb-4">
      <div class="container">
        <a class="navbar-brand fw-semibold" href="<?php echo $self; ?>">
          <i class="bi bi-shield-check me-1"></i> Remote — Admin serveur
        </a>
        <span class="badge text-bg-secondary">Base MySQL : prep_urgences</span>
      </div>
    </nav>

    <main class="container pb-5">
      <header class="page-header mb-4">
        <p class="eyebrow mb-1">API /api</p>
        <h1 class="h4 mb-1">Sauvegarde et nettoyage de la base distante</h1>
        <p class="text-secondary mb-0">Opérations exécutées directement sur le serveur (MySQL).</p>
      </header>

      <div class="row g-3">
        <div class="col-md-6 col-lg-4">
          <div class="card">
            <div class="card-body">
              <span class="op-icon text-info"><i class="bi bi-database-down"></i></span>
              <h2 class="h6 mt-2">Exporter la base de données</h2>
              <p class="text-secondary small">Sauvegarde JSON de toutes les tables.</p>
              <button class="btn btn-outline-primary btn-sm" type="button" data-action="export">Exporter</button>
            </div>
          </div>
        </div>

        <div class="col-md-6 col-lg-4">
          <div class="card">
            <div class="card-body">
              <span class="op-icon text-warning"><i class="bi bi-clipboard2-data"></i></span>
              <h2 class="h6 mt-2">Exporter les évaluations</h2>
              <p class="text-secondary small">JSON : evaluations, evaluation_piliers, evaluation_exigences, evaluation_questions.</p>
              <button class="btn btn-outline-primary btn-sm" type="button" data-action="export_evaluations">Exporter</button>
            </div>
          </div>
        </div>

        <div class="col-md-6 col-lg-4">
          <div class="card">
            <div class="card-body">
              <span class="op-icon text-danger"><i class="bi bi-database-x"></i></span>
              <h2 class="h6 mt-2">Supprimer la base de données</h2>
              <p class="text-secondary small">Vide toutes les tables du serveur.</p>
              <button class="btn btn-outline-danger btn-sm" type="button" data-action="purge">Supprimer</button>
            </div>
          </div>
        </div>

        <div class="col-md-6 col-lg-4">
          <div class="card">
            <div class="card-body">
              <span class="op-icon text-danger"><i class="bi bi-clipboard2-x"></i></span>
              <h2 class="h6 mt-2">Supprimer les évaluations</h2>
              <p class="text-secondary small">Vide les 3 tables d'évaluation uniquement.</p>
              <button class="btn btn-outline-danger btn-sm" type="button" data-action="purge_evaluations">Supprimer</button>
            </div>
          </div>
        </div>
      </div>

      <div class="mt-4" id="result" hidden>
        <div class="card">
          <div class="card-body">
            <span id="resultIcon"></span>
            <span id="resultTitle"></span>
            <pre class="res mt-2 mb-0" id="resultBody"></pre>
          </div>
        </div>
      </div>
    </main>

    <script>
    const CONFIRM = {
      purge: 'Vider TOUTES les tables du serveur MySQL ? Action irréversible.',
      purge_evaluations: 'Supprimer (logiquement) les évaluations du serveur MySQL ? Elles seront retirées de tous les terminaux au prochain pull.'
    };

    const download = (name, data) => {
      const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      const stamp = new Date().toISOString().replace(/[:]/g, '-').slice(0, 19);
      a.download = `${name}-${stamp}.json`;
      a.click();
      URL.revokeObjectURL(a.href);
    };

    const show = (ok, message, body) => {
      const box = document.getElementById('result');
      document.getElementById('resultIcon').className = ok ? 'result-ok bi bi-check-circle me-1' : 'result-err bi bi-x-circle me-1';
      document.getElementById('resultTitle').textContent = message;
      document.getElementById('resultBody').textContent = body || '';
      box.hidden = false;
    };

    document.querySelectorAll('[data-action]').forEach(btn => {
      btn.addEventListener('click', async () => {
        const action = btn.dataset.action;
        if (CONFIRM[action] && !confirm(CONFIRM[action])) return;

        btn.disabled = true;
        try {
          const res = await fetch(`index.php?c=admin&action=${action}`, { headers: { Accept: 'application/json' } });
          if (!res.ok) throw new Error(`HTTP ${res.status} ${res.statusText}`);
          const json = await res.json();
          if (!json.ok) throw new Error(json.error || 'action refusée');

          if (action === 'export' || action === 'export_evaluations') {
            download(`prep-urgences-serveur-${action}`, json.data);
            const n = Object.values(json.data).reduce((sum, rows) => sum + rows.length, 0);
            show(true, `Export réussi : ${n} enregistrement(s).`, JSON.stringify(json.data, null, 2).slice(0, 2000));
          } else {
            show(true, 'Suppression effectuée sur le serveur.', JSON.stringify(json.purged, null, 2));
          }
        } catch (e) {
          show(false, `Erreur : ${e.message}`);
        } finally {
          btn.disabled = false;
        }
      });
    });
    </script>
  </body>
</html>