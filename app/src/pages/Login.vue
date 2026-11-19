<script setup lang="ts">
import { ref } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import Logo from '../components/Logo.vue';
import { useStore } from '../store';
import { clearResetFlow } from '../passwordReset';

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
      error.value = result.error || 'Identifiants incorrects.';
      return;
    }
    // La synchronisation est pilotée par main.js : pull initial au lancement,
    // puis cycle push/pull toutes les 120 s une fois l'application active.
    const redirect = typeof route.query.redirect === 'string' ? route.query.redirect : '/';
    router.push(redirect);
  } catch (err) {
    console.error('Erreur de connexion :', err);
    error.value = `Erreur de connexion : ${err.message || err}`;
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
            <strong>Prep Sant&eacute;</strong>
            <small>Pr&eacute;paration aux Urgences</small>
          </span>
        </a>

        <div class="auth-heading">
          <p class="eyebrow mb-1">Connexion</p>
          <div class="partner-block">
            <marquee>
              <img v-for="(t,k) in partnerList" :src="t">
              <img v-for="(t,k) in partnerList" :src="t">
            </marquee>
          </div>
          <h1 v-show="false" id="loginTitle">Acc&eacute;der au dashboard</h1>
          <p v-show="false">Connectez-vous pour suivre les &eacute;valuations, les menaces et la progression des scores.</p>
        </div>

        <form class="auth-form" @submit.prevent="submit">
          <div>
            <label class="form-label" for="loginEmail">Email</label>
            <div class="input-group">
              <span class="input-group-text"><i class="bi bi-envelope"></i></span>
              <input class="form-control" id="loginEmail" name="email" type="email" autocomplete="email"
                placeholder="admin@prep-sante.cd" v-model.trim="email" required>
            </div>
          </div>

          <div>
            <div class="d-flex align-items-center justify-content-between gap-2">
              <label class="form-label" for="loginPassword">Mot de passe</label>
              <RouterLink class="auth-link small" to="/mot-de-passe-oublie">Mot de passe oubli&eacute; ?</RouterLink>
            </div>
            <div class="input-group">
              <span class="input-group-text"><i class="bi bi-lock"></i></span>
              <input class="form-control" id="loginPassword" name="password" type="password"
                autocomplete="current-password" placeholder="Votre mot de passe" v-model="password" required>
            </div>
          </div>

          <div class="form-check">
            <input class="form-check-input" type="checkbox" value="1" id="rememberSession" v-model="remember">
            <label class="form-check-label" for="rememberSession">Garder la session ouverte</label>
          </div>

          <div v-if="error" class="alert alert-danger py-2" role="alert">{{ error }}</div>

          <button class="btn btn-primary auth-submit" type="submit" :disabled="loading">
            <i class="bi" :class="loading ? 'bi-arrow-repeat' : 'bi-box-arrow-in-right'"></i>
            {{ loading ? 'Connexion...' : 'Se connecter' }}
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