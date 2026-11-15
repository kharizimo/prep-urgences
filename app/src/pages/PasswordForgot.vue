<script setup lang="ts">
// Etape 1/3 — demande du code OTP par e-mail.
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import Logo from '../components/Logo.vue';
import { requestOtp } from '../passwordReset';

const router = useRouter();

const email = ref('');
const error = ref('');
const info = ref('');
const loading = ref(false);
const devCode = ref('');

const submit = async () => {
  error.value = '';
  info.value = '';
  devCode.value = '';
  loading.value = true;
  try {
    const result = await requestOtp(email.value);
    if (result.ok !== true) {
      error.value = result.error || 'Demande impossible.';
      return;
    }
    // Serveur sans SMTP : le code est renvoye pour que le flux reste
    // testable en local (api/config : EXPOSE_CODE_ON_MAIL_FAILURE).
    if (result.dev_code) {
      devCode.value = result.dev_code;
    }
    info.value = result.message || 'Un code vient d\u2019\u00eatre envoy\u00e9.';
    // L'API ne dit jamais si le compte existe (anti-enumeration) :
    // on enchaîne donc toujours sur la saisie du code.
    router.push('/mot-de-passe-otp');
  } catch (err) {
    console.error('Erreur de demande de code :', err);
    error.value = `Erreur : ${err.message || err}`;
  } finally {
    loading.value = false;
  }
};
</script>

<template>
  <main class="auth-page">
    <section class="auth-shell">
      <div class="auth-card" aria-labelledby="forgotTitle">
        <a class="auth-brand" href="/">
          <Logo />
          <span>
            <strong>Prep Sant&eacute;</strong>
            <small>Pr&eacute;paration aux Urgences</small>
          </span>
        </a>

        <div class="auth-heading">
          <p class="eyebrow mb-1">R&eacute;cup&eacute;ration du compte</p>
          <h1 id="forgotTitle">Mot de passe oubli&eacute; ?</h1>
          <p>Saisissez l&rsquo;adresse e-mail de votre compte : nous vous enverrons un code de v&eacute;rification.</p>
        </div>

        <form class="auth-form" @submit.prevent="submit">
          <div>
            <label class="form-label" for="forgotEmail">Email</label>
            <div class="input-group">
              <span class="input-group-text"><i class="bi bi-envelope"></i></span>
              <input class="form-control" id="forgotEmail" name="email" type="email" autocomplete="email"
                placeholder="admin@prep-sante.cd" v-model.trim="email" required>
            </div>
          </div>

          <div v-if="info" class="alert alert-info py-2" role="status">
            {{ info }}
            <div v-if="devCode" class="mt-2">
              <strong>Mode local (aucun SMTP configur&eacute;)</strong> &mdash; votre code :
              <code class="fs-5">{{ devCode }}</code>
            </div>
          </div>

          <div v-if="error" class="alert alert-danger py-2" role="alert">{{ error }}</div>

          <button class="btn btn-primary auth-submit" type="submit" :disabled="loading">
            <i class="bi" :class="loading ? 'bi-arrow-repeat' : 'bi-send'"></i>
            {{ loading ? 'Envoi...' : 'Envoyer le code' }}
          </button>
        </form>

        <p class="auth-switch text-center mb-0">
          <RouterLink class="auth-link" to="/login">Retour &agrave; la connexion</RouterLink>
        </p>
      </div>
    </section>
  </main>
</template>
