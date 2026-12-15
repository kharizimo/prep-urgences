<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useStore } from '../store'
import { deleteUser, listUsers, resetUserPassword, setUserEtat, updateUser, createUser } from '../usersApi'
import { MIN_PASSWORD_LENGTH, ROLE_ORDER } from '../auth'
import { t, domainLabel } from '../i18n'

const store = useStore()

const users = ref([])
const search = ref('')
const formOpen = ref(false)
const formIsNew = ref(true)
const formError = ref('')
const loading = ref(false)
const listError = ref('')
const form = reactive({
  id: '',
  nom: '',
  email: '',
  role: '',
  province: '',
  etat: 'Actif',
  mot_de_passe: ''
})

// ---------------------------------------------------------------
// ANNUAIRE — servi par l'API (base en ligne), jamais la base locale.
// Le cache IndexedDB n'est qu'un miroir pour l'affichage hors ligne :
// toute ecriture passe par `usersApi`.
// ---------------------------------------------------------------
const load = async () => {
  loading.value = true
  listError.value = ''
  try {
    const result = await listUsers()
    if (result.ok !== true) {
      // Hors ligne ou session expirée : on ne remplace pas la liste
      // affichée par une page vide sans explication.
      listError.value = result.error || t('users.directoryUnavailable')
      return
    }
    users.value = [...result.users].sort((a, b) =>
      String(a.nom ?? '').localeCompare(String(b.nom ?? ''), 'fr', { sensitivity: 'base' })
    )
  } finally {
    loading.value = false
  }
}

// Options de province : provinces du référentiel + provinces déjà rattachées
// à des comptes (évite toute valeur orpheline dans le select).
const provinceOptions = computed(() => {
  const set = new Set(store.provinces)
  users.value.forEach(u => { if (u.province) set.add(u.province) })
  return [...set].sort()
})

// Rôles proposables : sans "Master" pour un Admin (seul Master le gère).
const roleOptions = computed(() => {
  const allowed = store.canManageMaster()
    ? ROLE_ORDER
    : ROLE_ORDER.filter(r => r !== 'Master')
  return allowed
})

const normalizedSearch = computed(() => search.value.trim().toLocaleLowerCase())

const filteredUsers = computed(() => users.value.filter(user =>
  !normalizedSearch.value ||
  [user.nom, user.email, user.role, user.province, user.etat].some(value =>
    String(value ?? '').toLocaleLowerCase().includes(normalizedSearch.value)
  )
))

const isMasterAccount = user => user.role === 'Master'
const isSelf = user => user.id === store.session?.id

const initials = nom =>
  String(nom ?? '')
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map(w => w[0].toLocaleUpperCase())
    .join('')

// Bouclier : seuls les comptes Master gèrent les comptes Master.
// Le serveur applique exactement la même règle (UsersApi) ; ce
// contrôle ne sert qu'à expliquer l'échec plutôt que de le subir.
const checkMasterGuard = user => {
  if (!isMasterAccount(user) || store.canManageMaster()) return true
  alert(t('users.masterOnly'))
  return false
}

const openAdd = () => {
  formIsNew.value = true
  formError.value = ''
  Object.assign(form, {
    id: '',
    nom: '',
    email: '',
    role: roleOptions.value[0] || '',
    province: store.provinces[0] || '',
    etat: 'Actif',
    mot_de_passe: ''
  })
  formOpen.value = true
}

const openEdit = user => {
  if (user.deleted === true) return
  if (!checkMasterGuard(user)) return
  if (isSelf(user) && !store.canManageMaster()) {
    alert(t('users.selfNonMasterEdit'))
    return
  }
  formIsNew.value = false
  formError.value = ''
  Object.assign(form, {
    id: user.id,
    nom: user.nom ?? '',
    email: user.email ?? '',
    role: user.role ?? '',
    // Un compte peut n'être rattaché à aucune province : on ne force
    // surtout pas la première province du référentiel à l'édition.
    province: user.province ?? '',
    etat: user.etat ?? 'Actif',
    mot_de_passe: ''
  })
  formOpen.value = true
}

const closeForm = () => { formOpen.value = false }

const saveUser = async () => {
  formError.value = ''
  if (!form.nom.trim()) return (formError.value = t('users.nameRequired'))
  if (!form.email.trim()) return (formError.value = t('users.emailRequired'))
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email.trim())) return (formError.value = t('users.emailInvalid'))
  if (!form.role) return (formError.value = t('users.roleRequired'))

  if (!store.canManageMaster() && form.role === 'Master') {
    return (formError.value = t('users.masterRoleOnly'))
  }
  if (!formIsNew.value && store.canManageMaster() && isSelf(users.value.find(u => String(u.id) === String(form.id))) && form.role !== 'Master') {
    return (formError.value = t('users.cannotRemoveOwnMaster'))
  }

  if (formIsNew.value && !form.mot_de_passe) return (formError.value = t('users.passwordRequired'))
  if (form.mot_de_passe && form.mot_de_passe.length < MIN_PASSWORD_LENGTH) {
    return (formError.value = t('users.passwordMin', { count: MIN_PASSWORD_LENGTH }))
  }

  loading.value = true
  try {
    let result
    if (formIsNew.value) {
      result = await createUser(form)
    } else {
      // Mot de passe : réinitialisation administrateur (route
      // users/password). Le serveur hache et révoque les sessions du
      // compte concerné. L'email n'est jamais transmis — l'identité du
      // compte reste stable, c'est aussi ce que le serveur attend.
      if (form.mot_de_passe) {
        const reset = await resetUserPassword(form.id, form.mot_de_passe, form.mot_de_passe)
        if (reset.ok !== true) {
          formError.value = reset.error || t('users.resetRefused')
          return
        }
      }
      result = await updateUser(form.id, {
        nom: form.nom.trim(),
        role: form.role,
        province: form.province,
        etat: form.etat
      })
    }

    if (result.ok !== true) {
      formError.value = result.error || t('users.saveError')
      return
    }
    formOpen.value = false
    await load()
  } catch (err) {
    console.error('Erreur lors de la sauvegarde :', err)
    formError.value = t('users.saveError')
  } finally {
    loading.value = false
  }
}

const toggleEtat = async user => {
  if (!checkMasterGuard(user)) return
  if (isSelf(user)) {
    alert(t('users.cannotBlockSelf'))
    return
  }
  const target = user.etat === 'Actif' ? 'Bloqué' : 'Actif'
  loading.value = true
  try {
    const result = await setUserEtat(user.id, target)
    if (result.ok !== true) {
      listError.value = result.error || t('users.opRefused')
      return
    }
    await load()
  } finally {
    loading.value = false
  }
}

const removeUser = async user => {
  if (!checkMasterGuard(user)) return
  if (isSelf(user)) {
    alert(t('users.cannotDeleteSelf'))
    return
  }
  if (!window.confirm(t('users.deleteConfirm', { name: user.nom, email: user.email }))) return
  loading.value = true
  try {
    const result = await deleteUser(user.id)
    if (result.ok !== true) {
      listError.value = result.error || t('users.deleteRefused')
      return
    }
    await load()
  } finally {
    loading.value = false
  }
}

const etatBadge = etat => etat === 'Actif' ? 'status-good' : 'status-low'
const roleBadge = role => role === 'Master' ? 'status-good' : role === 'Admin' ? 'status-mid' : role === 'Editeur' ? 'status-mid' : 'status-low'

onMounted(load)
</script>

<template>
  <section>
    <header class="page-header mb-4">
      <div>
        <p class="eyebrow mb-1">{{ t('users.eyebrow') }}</p>
        <h1 class="h4 mb-1">{{ t('users.title') }}</h1>
        <p class="text-secondary mb-0">{{ t('users.subtitle') }}</p>
      </div>
      <button v-if="store.can('users.create')" class="btn btn-primary profile-save-btn" type="button" @click="openAdd">
        <i class="bi bi-person-plus"></i>
        {{ t('health.add') }}
      </button>
    </header>

    <section class="row g-3">
      <div class="col-12 col-xl-4">
        <article class="card h-100">
          <div class="card-body">
            <div class="section-title">
              <i class="bi bi-person-add"></i>
              <h3>{{ formIsNew ? t('users.new') : t('users.edit') }}</h3>
            </div>

            <form v-if="formOpen" class="user-form" @submit.prevent="saveUser">
              <div>
                <label class="form-label" for="userName">{{ t('common.name') }}</label>
                <input class="form-control" id="userName" name="name" type="text" :placeholder="t('users.namePlaceholder')"
                  v-model.trim="form.nom" required>
              </div>
              <div>
                <label class="form-label" for="userEmail">{{ t('common.email') }}</label>
                <input class="form-control" id="userEmail" name="email" type="email" placeholder="utilisateur@prep-sante.cd"
                  v-model.trim="form.email" :disabled="!formIsNew" required>
              </div>
              <div>
                <label class="form-label" for="userRole">{{ t('common.role') }}</label>
                <select class="form-select" id="userRole" name="role" v-model="form.role" required>
                  <option value="" disabled>{{ t('health.select') }}</option>
                  <option v-for="role in roleOptions" :key="role" :value="role">{{ store.roleLabel(role) }}</option>
                </select>
              </div>
              <div>
                <label class="form-label" for="userProvince">{{ t('common.province') }}</label>
                <select class="form-select" id="userProvince" name="province" v-model="form.province">
                  <option value="">{{ t('users.none') }}</option>
                  <option v-for="province in provinceOptions" :key="province" :value="province">{{ province }}</option>
                </select>
              </div>
              <div>
                <label class="form-label" for="userEtat">{{ t('common.state') }}</label>
                <select class="form-select" id="userEtat" name="etat" v-model="form.etat" required>
                  <option value="Actif">{{ t('users.active') }}</option>
                  <option value="Bloqué">{{ t('users.blocked') }}</option>
                </select>
              </div>
              <div>
                <label class="form-label" for="userPassword">
                  {{ t('users.password') }} <small class="text-secondary">{{ formIsNew ? '' : t('users.passwordUnchanged') }}</small>
                </label>
                <input class="form-control" id="userPassword" name="password" type="password"
                  :placeholder="t('users.passwordPlaceholder', { count: MIN_PASSWORD_LENGTH })" v-model="form.mot_de_passe" :required="formIsNew">
                <small v-if="!formIsNew" class="text-secondary d-block mt-1">
                  {{ t('users.resetHelp') }}
                </small>
              </div>

              <div v-if="formError" class="alert alert-danger py-2 mb-0">{{ formError }}</div>

              <div class="d-flex gap-2">
                <button class="btn btn-primary auth-submit flex-grow-1" type="submit" :disabled="loading">
                  <i class="bi bi-check2-circle"></i>
                  {{ formIsNew ? t('users.saveNew') : t('users.saveEdit') }}
                </button>
                <button class="btn btn-light" type="button" @click="closeForm">{{ t('common.cancel') }}</button>
              </div>
            </form>

            <div v-else class="text-secondary small py-4 text-center">
              <i class="bi bi-person-plus d-block fs-3 mb-2"></i>
              {{ store.can('users.create') ? t('users.useAdd') : t('users.noCreateRights') }}
            </div>
          </div>
        </article>
      </div>

      <div class="col-12 col-xl-8">
        <article class="card">
          <div class="card-body">
            <div class="users-toolbar">
              <div class="section-title mb-0">
                <i class="bi bi-people"></i>
                <h3>{{ t('users.listTitle') }} <small class="text-secondary">({{ users.length }})</small></h3>
              </div>
              <div class="input-group users-search">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input v-model="search" class="form-control" type="search" :placeholder="t('common.search')" :aria-label="t('users.searchAria')">
              </div>
            </div>

            <div v-if="listError" class="alert alert-warning py-2" role="alert">
              <i class="bi bi-exclamation-triangle me-1"></i>{{ listError }}
              <button class="btn btn-link btn-sm p-0 ms-2" type="button" @click="load">{{ t('common.retry') }}</button>
            </div>

            <div class="table-responsive">
              <table class="table align-middle mb-0">
                <thead>
                  <tr>
                    <th>{{ t('common.name') }}</th>
                    <th>{{ t('common.email') }}</th>
                    <th>{{ t('common.role') }}</th>
                    <th>{{ t('common.province') }}</th>
                    <th>{{ t('common.state') }}</th>
                    <th class="text-end">{{ t('common.actions') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-if="filteredUsers.length === 0">
                    <td colspan="6" class="text-center text-secondary">
                      {{ loading ? t('common.loading') : t('users.empty') }}
                    </td>
                  </tr>
                  <tr v-for="user in filteredUsers" :key="user.id">
                    <td>
                      <span class="user-avatar me-2">{{ initials(user.nom) }}</span>
                      <strong>{{ user.nom }}</strong>
                    </td>
                    <td>{{ user.email }}</td>
                    <td><span class="score-badge" :class="roleBadge(user.role)">{{ store.roleLabel(user.role) }}</span></td>
                    <td>
                      <span v-if="user.province">{{ user.province }}</span>
                      <span v-else class="text-secondary fst-italic">{{ t('common.notAttached') }}</span>
                    </td>
                    <td><span class="score-badge" :class="etatBadge(user.etat)">{{ domainLabel('userState', user.etat) }}</span></td>
                    <td class="text-end">
                      <button class="btn btn-sm btn-light table-action" type="button" :title="t('common.edit')"
                        @click="openEdit(user)"><i class="bi bi-pencil"></i></button>
                      <button class="btn btn-sm btn-light table-action" type="button"
                        :title="user.etat === 'Actif' ? t('users.block') : t('users.unblock')"
                        @click="toggleEtat(user)">
                        <i class="bi" :class="user.etat === 'Actif' ? 'bi-lock' : 'bi-unlock'"></i>
                      </button>
                      <button v-if="store.can('users.delete')" class="btn btn-sm btn-light table-action text-danger"
                        type="button" :title="t('common.delete')" @click="removeUser(user)"><i class="bi bi-trash"></i></button>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </article>
      </div>
    </section>
  </section>
</template>
