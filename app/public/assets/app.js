// ---------------------------------------------------------------
// Préchargeur — la libération est pilotée par main.js à la fin du
// démarrage (chargement local des fixtures + montage Vue + navigation
// initiale). On ne masque JAMAIS l'écran sur un simple délai : le premier
// chargement des 33 846 ESS peut dépasser 8 s et laisserait sinon un écran
// blanc entre le préchargeur et la page.
// ---------------------------------------------------------------
(function () {
  let released = false;
  function release() {
    if (released) return;
    released = true;
    document.body.classList.add("loaded");
  }
  window.releasePreloader = release;

  // Au-delà de 15 s, on rassure l'utilisateur sans masquer le préchargeur.
  window.setTimeout(function () {
    if (released || document.getElementById("preloaderSlow")) return;
    const panel = document.querySelector(".preloader-panel");
    if (!panel) return;
    const note = document.createElement("small");
    note.id = "preloaderSlow";
    note.textContent = "Le chargement est plus long que prévu…";
    panel.appendChild(note);
  }, 15000);
})();