<script setup lang="ts">
import {computed, ref} from 'vue';
import Logo from './Logo.vue';
import LangFlag from './LangFlag.vue';
import {useRoute, useRouter} from 'vue-router';
import {useStore} from '../store';

const route = useRoute();
const router = useRouter();
const store = useStore();

// Sélecteur de langue — VOLONTAIREMENT NON FONCTIONNEL : seule
// l'interface du menu est en place, aucune traduction n'est appliquée.
const langues = [
  {code: 'fr', nom: 'Français'},
  {code: 'en', nom: 'English'},
  {code: 'es', nom: 'Español'}
];
const langueCourante = ref(langues[0]);

const initiales = () => {
  const nom = store.currentUser?.nom || '?';
  return nom.split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0].toLocaleUpperCase()).join('') || '?';
};

// Le menu « Paramètres » regroupe Utilisateurs, le référentiel
// sanitaire et Remote : il reste actif sur n'importe lequel de ces
// écrans, et disparaît si le rôle n'a accès à aucun d'eux.
const PARAMETRES = ['/users', '/provinces', '/zones-sante', '/aires-sante', '/ess', '/remote'];
const parametresActif = computed(() => PARAMETRES.includes(route.path));

const doLogout = () => {
  store.logout();
  router.push('/login');
};
</script>

<template><nav class="app-shell navbar navbar-expand-lg sticky-top">
  <div class="container">
    <a class="navbar-brand d-flex align-items-center gap-2" href="/">
      <Logo />
      <span>
            <strong>Prep Urgences</strong>
            <small>Pr&eacute;paration aux Urgences</small>
      </span>
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNavigation" aria-controls="mainNavigation" aria-expanded="false" aria-label="Afficher le menu">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="mainNavigation">
      <ul class="navbar-nav main-menu me-lg-auto ms-lg-4 my-3 my-lg-0" v-if="store.isLoggedIn">
        <li class="nav-item">
          <RouterLink class="nav-link" aria-current="page" :class="{'active':route.path==='/'}" to="/">
            <i class="bi bi-speedometer2"></i>
            Dashboard
          </RouterLink>
        </li>
        <li class="nav-item">
          <RouterLink class="nav-link" :class="{'active':route.path==='/evaluations'}" to="/evaluations">
            <i class="bi bi-clipboard2-check"></i>
            Evaluation
          </RouterLink>
        </li>
        <li class="nav-item">
          <RouterLink class="nav-link" :class="{'active':route.path==='/referentiel'}" to="/referentiel">
            <i class="bi bi-journal-bookmark"></i>
            R&eacute;f&eacute;rentiel
          </RouterLink>
        </li>
        <li v-if="store.can('users.view') || store.can('sanitaire.view') || store.can('remote.view')" class="nav-item dropdown">
          <button class="nav-link dropdown-toggle" :class="{'active':parametresActif}" type="button" data-bs-toggle="dropdown" aria-expanded="false">
            <i class="bi bi-gear"></i>
            Param&egrave;tres
          </button>
          <ul class="dropdown-menu shadow-sm">
            <li v-if="store.can('users.view')">
              <RouterLink class="dropdown-item" :class="{'active':route.path==='/users'}" to="/users">
                <i class="bi bi-people"></i>
                Utilisateurs
              </RouterLink>
            </li>
            <template v-if="store.can('sanitaire.view')">
              <li>
                <RouterLink class="dropdown-item" :class="{'active':route.path==='/provinces'}" to="/provinces">
                  <i class="bi bi-geo"></i>
                  Provinces
                </RouterLink>
              </li>
              <li>
                <RouterLink class="dropdown-item" :class="{'active':route.path==='/zones-sante'}" to="/zones-sante">
                  <i class="bi bi-diagram-2"></i>
                  Zones de sant&eacute;
                </RouterLink>
              </li>
              <li>
                <RouterLink class="dropdown-item" :class="{'active':route.path==='/aires-sante'}" to="/aires-sante">
                  <i class="bi bi-bounding-box"></i>
                  Aires de sant&eacute;
                </RouterLink>
              </li>
              <li>
                <RouterLink class="dropdown-item" :class="{'active':route.path==='/ess'}" to="/ess">
                  <i class="bi bi-hospital"></i>
                  ESS
                </RouterLink>
              </li>
            </template>
            <li v-if="store.can('remote.view')">
              <RouterLink class="dropdown-item" :class="{'active':route.path==='/remote'}" to="/remote">
                <i class="bi bi-cloud-arrow-up"></i>
                Remote
              </RouterLink>
            </li>
          </ul>
        </li>
      </ul>
      <div class="navbar-actions d-flex align-items-lg-center gap-2">
        <div class="dropdown lang-menu">
          <button class="btn btn-sm btn-light dropdown-toggle lang-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" :aria-label="'Langue : ' + langueCourante.nom">
            <!-- <LangFlag :code="langueCourante.code" /> -->
            <span class="lang-name">{{ langueCourante.nom }}</span>
          </button>
          <ul class="dropdown-menu dropdown-menu-end shadow-sm">
            <li v-for="langue in langues" :key="langue.code">
              <button
                class="dropdown-item d-flex align-items-center gap-2"
                :class="{'active':langue.code === langueCourante.code}"
                type="button"
                @click="langueCourante = langue"
              >
                <!-- <LangFlag :code="langue.code" /> -->
                <span>{{ langue.nom }}</span>
                <i v-if="langue.code === langueCourante.code" class="bi bi-check-lg ms-auto"></i>
              </button>
            </li>
          </ul>
        </div>
        <template v-if="store.isLoggedIn">
          <div class="dropdown user-menu">
            <button class="btn btn-sm btn-light dropdown-toggle user-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
              <span class="user-avatar">{{ initiales() }}</span>
              <span class="user-meta">
                <strong>{{ store.currentUser?.nom }}</strong>
                <small>{{ store.roleLabel(store.currentUser?.role) }}</small>
              </span>
            </button>
            <ul class="dropdown-menu dropdown-menu-end shadow-sm">
              <li>
                <span class="dropdown-item disabled d-flex justify-content-between gap-2">
                  <span>{{ store.currentUser?.email }}</span>
                </span>
              </li>
              <li>
                <span class="dropdown-item disabled">
                  <i class="bi bi-geo-alt"></i>
                  {{ store.currentUser?.province || 'Non rattach&eacute;' }}
                </span>
              </li>
              <li><hr class="dropdown-divider"></li>
              <li>
                <a class="dropdown-item text-danger" href="#" @click.prevent="doLogout">
                  <i class="bi bi-box-arrow-right"></i>
                  D&eacute;connexion
                </a>
              </li>
            </ul>
          </div>
        </template>
        <template v-else>
          <RouterLink class="btn btn-outline-primary btn-sm" to="/login">
            <i class="bi bi-box-arrow-in-right"></i>
            Connexion
          </RouterLink>
        </template>
      </div>
    </div>
  </div>
</nav></template>