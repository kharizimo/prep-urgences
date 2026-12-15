<script setup lang="ts">
import {computed} from 'vue';
import Logo from './Logo.vue';
import LanguageSwitcher from './LanguageSwitcher.vue';
import {useRoute, useRouter} from 'vue-router';
import {useStore} from '../store';
import {t} from '../i18n';

const route = useRoute();
const router = useRouter();
const store = useStore();

const initiales = () => {
  const nom = store.currentUser?.nom || '?';
  return nom.split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0].toLocaleUpperCase()).join('') || '?';
};

// Le menu « Référentiel » regroupe Risques sanitaires et Pyramide sanitaire.
const REFERENTIEL_ROUTES = ['/referentiel', '/pyramide-sanitaire', '/provinces', '/zones-sante', '/aires-sante', '/ess'];
const referentielActif = computed(() => REFERENTIEL_ROUTES.includes(route.path));

// Le menu « Paramètres » regroupe Utilisateurs et Remote : il reste actif sur
// n'importe lequel de ces écrans, et disparaît si le rôle n'a accès à aucun d'eux.
const PARAMETRES = ['/users', '/remote'];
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
            <strong>{{ t('app.name') }}</strong>
            <small>{{ t('app.subtitle') }}</small>
      </span>
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNavigation" aria-controls="mainNavigation" aria-expanded="false" :aria-label="t('nav.showMenu')">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="mainNavigation">
      <ul class="navbar-nav main-menu me-lg-auto ms-lg-4 my-3 my-lg-0" v-if="store.isLoggedIn">
        <li class="nav-item">
          <RouterLink class="nav-link" aria-current="page" :class="{'active':route.path==='/'}" to="/">
            <i class="bi bi-speedometer2"></i>
            {{ t('nav.dashboard') }}
          </RouterLink>
        </li>
        <li class="nav-item">
          <RouterLink class="nav-link" :class="{'active':route.path==='/evaluations'}" to="/evaluations">
            <i class="bi bi-clipboard2-check"></i>
            {{ t('nav.evaluation') }}
          </RouterLink>
        </li>
        <li class="nav-item dropdown">
          <button class="nav-link dropdown-toggle" :class="{'active':referentielActif}" type="button" data-bs-toggle="dropdown" aria-expanded="false">
            <i class="bi bi-journal-bookmark"></i>
            {{ t('nav.referentiel') }}
          </button>
          <ul class="dropdown-menu shadow-sm">
            <li>
              <RouterLink class="dropdown-item" :class="{'active':route.path==='/referentiel'}" to="/referentiel">
                <i class="bi bi-virus2"></i>
                {{ t('nav.risquesSanitaires') }}
              </RouterLink>
            </li>
            <li>
              <RouterLink
                class="dropdown-item"
                :class="{'active':['/pyramide-sanitaire','/provinces','/zones-sante','/aires-sante','/ess'].includes(route.path)}"
                to="/pyramide-sanitaire"
              >
                <i class="bi bi-diagram-3"></i>
                {{ t('nav.pyramideSanitaire') }}
              </RouterLink>
            </li>
          </ul>
        </li>
        <li v-if="store.can('users.view') || store.can('remote.view')" class="nav-item dropdown">
          <button class="nav-link dropdown-toggle" :class="{'active':parametresActif}" type="button" data-bs-toggle="dropdown" aria-expanded="false">
            <i class="bi bi-gear"></i>
            {{ t('nav.settings') }}
          </button>
          <ul class="dropdown-menu shadow-sm">
            <li v-if="store.can('users.view')">
              <RouterLink class="dropdown-item" :class="{'active':route.path==='/users'}" to="/users">
                <i class="bi bi-people"></i>
                {{ t('nav.users') }}
              </RouterLink>
            </li>
            <li v-if="store.can('remote.view')">
              <RouterLink class="dropdown-item" :class="{'active':route.path==='/remote'}" to="/remote">
                <i class="bi bi-cloud-arrow-up"></i>
                {{ t('nav.remote') }}
              </RouterLink>
            </li>
          </ul>
        </li>
      </ul>
      <div class="navbar-actions d-flex align-items-lg-center gap-2">
        <LanguageSwitcher />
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
                  {{ store.currentUser?.province || t('common.notAttached') }}
                </span>
              </li>
              <li><hr class="dropdown-divider"></li>
              <li>
                <a class="dropdown-item text-danger" href="#" @click.prevent="doLogout">
                  <i class="bi bi-box-arrow-right"></i>
                  {{ t('nav.logout') }}
                </a>
              </li>
            </ul>
          </div>
        </template>
        <template v-else>
          <RouterLink class="btn btn-outline-primary btn-sm" to="/login">
            <i class="bi bi-box-arrow-in-right"></i>
            {{ t('nav.login') }}
          </RouterLink>
        </template>
      </div>
    </div>
  </div>
</nav></template>
