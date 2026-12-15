<script setup lang="ts">
// Etape 2/3 — saisie du code OTP recu par e-mail.
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import Logo from '../components/Logo.vue';
import { clearResetFlow, requestOtp, resetEmail, verifyOtp } from '../passwordReset';
import { t } from '../i18n';

const router = useRouter();

const code = ref('');
const error = ref('');
const info = ref('');
const loading = ref(false);
const resending = ref(false);
const resendAvailable = ref(true);

const maskedEmail = computed(() => {
  const address = resetEmail.value;
  if (!address) return '';
  const [name, domain] = address.split('@');
  if (!domain) return address;
  const head = name.slice(0, 2);
  return `${head}${'*'.repeat(Math.max(name.length - 2, 2))}@${domain}`;
});

const submit = async () => {
  error.value = '';
  loading.value = true;
  try {
    const result = await verifyOtp(resetEmail.value, code.value);
    if (result.ok !== true) {
      error.value = result.error || t('auth.invalidCode');
      return;
    }
    router.push('/mot-de-passe-nouveau');
  } catch (err) {
    console.error('Erreur de verification du code :', err);
    error.value = t('auth.requestError', { message: err.message || err });
  } finally {
    loading.value = false;
  }
};

const resend = async () => {
  error.value = '';
  resending.value = true;
  try {
    const result = await requestOtp(resetEmail.value);
    if (result.ok !== true) {
      error.value = result.error || t('auth.resendImpossible');
      return;
    }
    info.value = t('auth.resendSent');
    code.value = '';
  } catch (err) {
    console.error('Erreur de renvoi du code :', err);
    error.value = t('auth.requestError', { message: err.message || err });
  } finally {
    resending.value = false;
  }
};

onMounted(() => {
  // Procedure interrompue (rechargement) : on reprend depuis l'etape 1.
  if (!resetEmail.value) {
    router.replace('/mot-de-passe-oublie');
  }
});
</script>

<template>
  <main class="auth-page">
    <section class="auth-shell">
      <div class="auth-card" aria-labelledby="otpTitle">
        <a class="auth-brand" href="/">
          <Logo />
          <span>
            <strong>{{ t('app.brand') }}</strong>
            <small>{{ t('app.brandSubtitle') }}</small>
          </span>
        </a>

        <div class="auth-heading">
          <p class="eyebrow mb-1">{{ t('auth.step2') }}</p>
          <h1 id="otpTitle">{{ t('auth.otpTitle') }}</h1>
          <p>
            {{ t('auth.otpSubtitle') }}
            <span v-if="maskedEmail"> {{ t('auth.otpSubtitleTo', { email: '' }) }}<strong>{{ maskedEmail }}</strong></span>.
          </p>
        </div>

        <form class="auth-form" @submit.prevent="submit">
          <div>
            <label class="form-label" for="otpCode">{{ t('auth.code') }}</label>
            <div class="input-group">
              <span class="input-group-text"><i class="bi bi-key"></i></span>
              <input class="form-control text-center" id="otpCode" name="code" type="text"
                inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]*"
                placeholder="000000" v-model="code" required>
            </div>
          </div>

          <div v-if="info" class="alert alert-info py-2" role="status">{{ info }}</div>
          <div v-if="error" class="alert alert-danger py-2" role="alert">{{ error }}</div>

          <button class="btn btn-primary auth-submit" type="submit" :disabled="loading">
            <i class="bi" :class="loading ? 'bi-arrow-repeat' : 'bi-shield-check'"></i>
            {{ loading ? t('auth.verifying') : t('auth.verifyCode') }}
          </button>
        </form>

        <div class="auth-actions d-flex justify-content-between gap-2">
          <RouterLink class="auth-link small" to="/mot-de-passe-oublie">{{ t('auth.changeEmail') }}</RouterLink>
          <button class="btn btn-link p-0 small" type="button" :disabled="resending" @click="resend">
            {{ resending ? t('auth.sending') : t('auth.resendCode') }}
          </button>
        </div>
      </div>
    </section>
  </main>
</template>
