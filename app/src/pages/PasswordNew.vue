<script setup lang="ts">
// Etape 3/3 — definition du nouveau mot de passe.
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import Logo from '../components/Logo.vue';
import { applyNewPassword, clearResetFlow, resetEmail } from '../passwordReset';
import { MIN_PASSWORD_LENGTH } from '../auth';
import { t } from '../i18n';

const router = useRouter();

const password = ref('');
const confirmation = ref('');
const show = ref(false);
const error = ref('');
const loading = ref(false);

// Meme regle que le formulaire de creation de compte (auth.js /
// Users.vue) : la longueur minimale, rien de plus.
const rules = computed(() => [
  { label: t('auth.minChars', { count: MIN_PASSWORD_LENGTH }), ok: password.value.length >= MIN_PASSWORD_LENGTH }
]);
const valid = computed(() => password.value.length > 0 && rules.value.every(r => r.ok));
const maskedEmail = computed(() => resetEmail.value || '');

const submit = async () => {
  error.value = '';
  loading.value = true;
  try {
    const result = await applyNewPassword(resetEmail.value, password.value, confirmation.value);
    if (result.ok !== true) {
      error.value = result.error || t('auth.resetImpossible');
      return;
    }
    alert(t('auth.resetSuccess'));
    router.push('/login');
  } catch (err) {
    console.error("Erreur de réinitialisation du mot de passe :", err);
    error.value = t('auth.requestError', { message: err.message || err });
  } finally {
    loading.value = false;
  }
};

const back = () => {
  clearResetFlow();
  router.push('/login');
};

onMounted(() => {
  // Sans jeton delivre par l'etape 2, la procedure est rompue.
  if (!resetEmail.value) {
    router.replace('/mot-de-passe-oublie');
  }
});
</script>

<template>
  <main class="auth-page">
    <section class="auth-shell">
      <div class="auth-card" aria-labelledby="newTitle">
        <a class="auth-brand" href="/">
          <Logo />
          <span>
            <strong>{{ t('app.brand') }}</strong>
            <small>{{ t('app.brandSubtitle') }}</small>
          </span>
        </a>

        <div class="auth-heading">
          <p class="eyebrow mb-1">{{ t('auth.step3') }}</p>
          <h1 id="newTitle">{{ t('auth.newTitle') }}</h1>
          <p>
            {{ t('auth.newSubtitleFor') }}
            <strong v-if="maskedEmail">{{ maskedEmail }}</strong>.
          </p>
        </div>

        <form class="auth-form" @submit.prevent="submit">
          <div>
            <label class="form-label" for="newPassword">{{ t('auth.password') }}</label>
            <div class="input-group">
              <span class="input-group-text"><i class="bi bi-lock"></i></span>
              <input class="form-control" id="newPassword" name="password"
                :type="show ? 'text' : 'password'" autocomplete="new-password"
                :placeholder="t('auth.newPasswordPlaceholder')" v-model="password" required>
              <button class="btn btn-outline-secondary" type="button" tabindex="-1"
                :aria-label="show ? t('auth.hidePassword') : t('auth.showPassword')"
                @click="show = !show">
                <i class="bi" :class="show ? 'bi-eye-slash' : 'bi-eye'"></i>
              </button>
            </div>
            <ul class="pw-rules list-unstyled mb-0 mt-2 small">
              <li v-for="rule in rules" :key="rule.label" :class="rule.ok ? 'text-success' : 'text-muted'">
                <i class="bi" :class="rule.ok ? 'bi-check2-circle' : 'bi-circle'"></i>
                {{ rule.label }}
              </li>
            </ul>
          </div>

          <div>
            <label class="form-label" for="newConfirm">{{ t('auth.confirmPassword') }}</label>
            <div class="input-group">
              <span class="input-group-text"><i class="bi bi-lock-fill"></i></span>
              <input class="form-control" id="newConfirm" name="confirmation"
                :type="show ? 'text' : 'password'" autocomplete="new-password"
                :placeholder="t('auth.confirmPlaceholder')" v-model="confirmation" required>
            </div>
          </div>

          <div v-if="error" class="alert alert-danger py-2" role="alert">{{ error }}</div>

          <button class="btn btn-primary auth-submit" type="submit"
            :disabled="loading || !valid || confirmation !== password">
            <i class="bi" :class="loading ? 'bi-arrow-repeat' : 'bi-check2-circle'"></i>
            {{ loading ? t('form.saving') : t('auth.resetPassword') }}
          </button>
        </form>

        <p class="auth-switch text-center mb-0">
          <a class="auth-link" href="#" @click.prevent="back">{{ t('auth.cancelAndBack') }}</a>
        </p>
      </div>
    </section>
  </main>
</template>
