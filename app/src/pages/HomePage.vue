<script setup>
import CarteRDC from '../components/home-page/CarteRDC.vue';
import Evaluations from '../components/home-page/Evaluations.vue';
import Evolution from '../components/home-page/Evolution.vue';
import Filter from '../components/home-page/Filter.vue';
import Indicateurs from '../components/home-page/Indicateurs.vue';
import NiveauPrep from '../components/home-page/NiveauPrep.vue';
import ScorePilier from '../components/home-page/ScorePilier.vue';
import Sidebar from '../components/home-page/Sidebar.vue';
</script>
<template>
        <section class="row g-3 mb-4 dashboard-top">
          <div class="col-12 col-lg-5 dashboard-top__threats">
            <Sidebar/>
          </div>

          <div class="col-12 col-lg-7">
            <div class="row g-3 h-100">
              <div class="col-12"><Filter/></div>
              <div class="col-12"><Indicateurs/></div>
              <div class="col-12"><NiveauPrep/></div>
            </div>
          </div>
        </section>

        <section class="row g-3 mb-4">
          <div class="col-12">
            <CarteRDC/>
          </div>
        </section>

        <section class="row g-3 mb-4">
          <div class="col-12">
            <Evolution/>
          </div>
        </section>

        <section class="row g-3 mb-4">
          <div class="col-12 col-lg-4">
            <ScorePilier/>
          </div>
          <div class="col-12 col-lg-8">
            <Evaluations/>
          </div>
        </section>
</template>

<style scoped>
/* Sur grand écran, la colonne des menaces ne doit pas imposer sa hauteur
   à la ligne : sans cela, la liste des menaces rend la carte plus haute
   que les sections de droite et laisse un grand vide sous celles-ci.
   La carte est donc retirée du flux pour que la pile de droite (filtre,
   indicateurs, niveau de préparation) fixe la hauteur de la ligne. La
   carte prend alors exactement cette hauteur et sa liste défile à
   l'intérieur. Les marges latérales correspondent au gutter Bootstrap
   pour ne pas empiéter sur la colonne voisine. */
@media (min-width: 992px) {
  .dashboard-top__threats {
    min-height: 0;
    position: relative;
  }

  .dashboard-top__threats :deep(.home-threats-card) {
    bottom: 0;
    left: calc(var(--bs-gutter-x, 1rem) * .5);
    position: absolute;
    right: calc(var(--bs-gutter-x, 1rem) * .5);
    top: 0;
  }
}
</style>