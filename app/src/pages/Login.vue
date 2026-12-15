<script setup lang="ts">
import { ref } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import Logo from '../components/Logo.vue';
import { useStore } from '../store';
import { initialPull } from '../boot';
import { clearResetFlow } from '../passwordReset';
import { t } from '../i18n';

const store = useStore();
const router = useRouter();
const route = useRoute();

// Une procedure de reinitialisation laisse un jeton en memoire ;
// revenir a la connexion sans l'avoir termine l'annule.
clearResetFlow();

const email = ref('');
const password = ref('');
const remember = ref(true);
const error = ref('');
const loading = ref(false);
const partnerList=[
  'bm','gates','gavi','heprr','oms'
].map(v=>`/img/${v}.png`)

const submit = async () => {
  error.value = '';
  loading.value = true;
  try {
    const result = await store.login(email.value, password.value);
    if (result.ok !== true) {
      error.value = result.error || t('auth.invalidCredentials');
      return;
    }
    // Le jeton vient d'être créé : on peut rapatrier les données autorisées
    // avant d'afficher le tableau de bord. Un échec réseau ne bloque pas la
    // connexion, l'ordonnanceur réessaiera.
    try {
      await initialPull();
    } catch (err) {
      console.error('[sync] pull initial après connexion :', err);
    }
    const redirect = typeof route.query.redirect === 'string' ? route.query.redirect : '/';
    router.push(redirect);
  } catch (err) {
    console.error('Erreur de connexion :', err);
    error.value = t('auth.connectionError', { message: err.message || err });
  } finally {
    loading.value = false;
  }
};
</script>

<template>
  <main class="auth-page">
    <section class="auth-shell">
      <div class="auth-card" aria-labelledby="loginTitle">
        <a class="auth-brand" href="/">
          <Logo />
          <span>
            <strong>{{ t('app.brand') }}</strong>
            <small>{{ t('app.brandSubtitle') }}</small>
          </span>
        </a>

        <div class="auth-heading">
          <p class="eyebrow mb-1">{{ t('auth.loginEyebrow') }}</p>
          <div class="partner-block">
            <marquee>
              <img v-for="(partner, k) in partnerList" :key="`a-${k}`" :src="partner" alt="">
              <img v-for="(partner, k) in partnerList" :key="`b-${k}`" :src="partner" alt="">
            </marquee>
          </div>
          <h1 v-show="false" id="loginTitle">{{ t('auth.loginTitle') }}</h1>
          <p v-show="false">{{ t('auth.loginSubtitle') }}</p>
        </div>

        <form class="auth-form" @submit.prevent="submit">
          <div>
            <label class="form-label" for="loginEmail">{{ t('auth.email') }}</label>
            <div class="input-group">
              <span class="input-group-text"><i class="bi bi-envelope"></i></span>
              <input class="form-control" id="loginEmail" name="email" type="email" autocomplete="email"
                placeholder="admin@prep-sante.cd" v-model.trim="email" required>
            </div>
          </div>

          <div>
            <div class="d-flex align-items-center justify-content-between gap-2">
              <label class="form-label" for="loginPassword">{{ t('auth.password') }}</label>
              <RouterLink class="auth-link small" to="/mot-de-passe-oublie">{{ t('auth.forgot') }}</RouterLink>
            </div>
            <div class="input-group">
              <span class="input-group-text"><i class="bi bi-lock"></i></span>
              <input class="form-control" id="loginPassword" name="password" type="password"
                autocomplete="current-password" :placeholder="t('auth.passwordPlaceholder')" v-model="password" required>
            </div>
          </div>

          <div class="form-check">
            <input class="form-check-input" type="checkbox" value="1" id="rememberSession" v-model="remember">
            <label class="form-check-label" for="rememberSession">{{ t('auth.remember') }}</label>
          </div>

          <div v-if="error" class="alert alert-danger py-2" role="alert">{{ error }}</div>

          <button class="btn btn-primary auth-submit" type="submit" :disabled="loading">
            <i class="bi" :class="loading ? 'bi-arrow-repeat' : 'bi-box-arrow-in-right'"></i>
            {{ loading ? t('auth.loggingIn') : t('auth.login') }}
          </button>
        </form>

        <p v-show="false" class="auth-switch small mb-2">Comptes de d&eacute;monstration : <code>editeur@prep-sante.cd</code> /
          <code>observateur@prep-sante.cd</code> / <code>master@prep-sante.cd</code> (mot de passe <code>Prep@2026</code>)</p>
      </div>
    </section>
  </main>
</template>
<style>
.partner-block{
  background-color: whitesmoke;
  overflow: hidden;
  border-radius: 10px;
}
.partner-block marquee img{
  height:40px;
  margin: 5px;
}
</style>
