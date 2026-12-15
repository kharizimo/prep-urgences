<template><aside class="evaluation-detail-sidebar">
  <section class="card">
    <div class="card-body">
      <div class="section-title">
        <i class="bi bi-speedometer2"></i>
        <h3>{{ t('detail.readinessTitle') }}</h3>
      </div>
      <div class="readiness-panel">
        <strong>{{ score }}%</strong>
        <span class="score-badge" :class="band.class">{{ t(`scoreBand.${band.key}`) }}</span>
        <div class="progress" role="progressbar" :aria-valuenow="score" aria-valuemin="0" aria-valuemax="100" :aria-label="t('detail.readinessAria')">
          <div class="progress-bar" :class="band.bar" :style="{width: score+'%'}"></div>
        </div>
        <div class="critical-comment-box">{{ t(band.comment) }}</div>
      </div>
    </div>
  </section>
  <section class="card">
    <div class="card-body">
      <div class="section-title">
        <i class="bi bi-info-circle"></i>
        <h3>{{ t('detail.metadata') }}</h3>
      </div>
      <div class="metadata-list">
        <div class="metadata-item">
          <small>{{ t('detail.axisLabel') }}</small>
          <strong>{{ domainLabel('axe', data.axe) }}</strong>
        </div>
        <div class="metadata-item">
          <small>{{ t('common.threat') }}</small>
          <strong>{{ data.menace_lib }}</strong>
        </div>
        <div class="metadata-item">
          <small>{{ t('common.province') }}</small>
          <strong>{{ data.province }}</strong>
        </div>
        <div class="metadata-item">
          <small>{{ t('common.level') }}</small>
          <strong>{{ domainLabel('level', data.niveau) }}</strong>
        </div>
        <div class="metadata-item">
          <small>{{ t('common.entity') }}</small>
          <strong>{{ data.entite }}</strong>
        </div>
      </div>
      <div class="metadata-edit-grid mt-3">
        <div>
          <label class="form-label" for="detailPeriod">{{ t('common.period') }}</label>
          <input class="form-control" id="detailPeriod" type="date" v-model="data.periode" :disabled="disabled">
        </div>
        <div>
          <label class="form-label" for="detailParticipants">{{ t('common.participants') }}</label>
          <textarea class="form-control" id="detailParticipants" rows="4" v-model="data.participants" :disabled="disabled"></textarea>
        </div>
        <div>
          <label class="form-label" for="detailComments">{{ t('detail.comments') }}</label>
          <textarea class="form-control" id="detailComments" rows="4" v-model="data.commentaires" :disabled="disabled"></textarea>
        </div>
      </div>
    </div>
  </section>
</aside></template>
<script setup>
import { computed } from 'vue'
import { t, domainLabel } from '../../i18n'

const props = defineProps({
  data: Object,
  // Verrouille les champs éditables : évaluation validée ou utilisateur
  // sans droit `evaluation.edit` (sinon il pouvait saisir puis perdre
  // ses modifications, faute de bouton Enregistrer).
  disabled: { type: Boolean, default: false }
})
const score = computed(() => Number(props.data?.score) || 0)
const band = computed(() => {
  if (score.value < 65) return { key: 'insufficient', class: 'status-low', bar: 'bg-danger', comment: 'detail.readinessCommentLow' }
  if (score.value <= 85) return { key: 'partial', class: 'status-mid', bar: 'bg-warning', comment: 'detail.readinessComment' }
  return { key: 'prepared', class: 'status-good', bar: 'bg-success', comment: 'detail.readinessCommentPrepared' }
})
</script>
