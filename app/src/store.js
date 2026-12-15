import {defineStore} from 'pinia'
import {computed, ref} from 'vue'
import {getProvinces} from './ess'
import {apiLogin, apiLogout, apiMe, clearToken, getToken, isTokenExpired} from './authApi'
import {ROLE_PERMISSIONS, ROLE_ORDER} from './auth'
import {domainLabel} from './i18n'
import {provinceScope} from './scope'

export const useStore = defineStore('main',()=>{
    const CONSTANTES = ref({
        axe : ['Global','Hopitaux','Rapide'],
        niveau : ['Niveau Central','DPS','Zones de santé','Aire de santé',"Point d'Entrée",'ESS'],
    })
    // Provinces chargées dynamiquement depuis la table "provinces" (src/ess.js).
    // Repli sur une liste minimale si le référentiel n'est pas encore chargé.
    // NB : les intitulés doivent correspondre à ceux du seed.json.
    const FALLBACK_PROVINCES = ['Niveau Central','Kinshasa','Kwilu','Equateur','Nord Kivu','Sud Kivu']
    const provinces = ref(FALLBACK_PROVINCES)
    const STATES = ref({menace_id:'',niveau:'',province:'',entite:'',axe:''})

    const loadProvinces = async () => {
        const list = await getProvinces()
        provinces.value = list.length ? list : FALLBACK_PROVINCES
        // Périmètre provincial : un compte non-Master rattaché à une
        // province ne travaille que sur celle-ci. Le filtre d'écran est
        // calé sur cette province et n'est plus ramené au niveau central.
        if (provinceScope(session.value) !== null) {
            STATES.value.province = String(session.value.province)
            return provinces.value
        }
        // Sélection par défaut : « Niveau Central » (niveau national, jamais
        // présent dans le référentiel ESS). Une sélection existante valide est
        // conservée ; toute autre valeur est ramenée à « Niveau Central ».
        const keep = STATES.value.province &&
            (STATES.value.province === 'Niveau Central' || provinces.value.includes(STATES.value.province))
        if (!keep) STATES.value.province = 'Niveau Central'
        return provinces.value
    }

    // ---------------------------------------------------------------
    // AUTHENTIFICATION — le serveur est la seule source de verite.
    //   Les comptes sont dans la base EN LIGNE (`auth_users`) ; aucune
    //   table de comptes ne subsiste dans le navigateur et aucun hash
    //   de mot de passe n'y est calcule.
    //   Le profil affiche (nom, role, province) est une simple copie
    //   de ce que l'API a renvoye au login — le serveur peut donc
    //   changer un role ou bloquer un compte sans rien reinstaller.
    //   session : { id, nom, email, role, province, etat }
    // ---------------------------------------------------------------
    const SESSION_KEY = 'prep-urgences.session'
    const session = ref(null)

    // Restauration synchrone (garde de routes) : on relit le profil
    // mis en cache ET le jeton. `refreshSession` interroge ensuite le
    // serveur pour confirmer que la session est toujours ouverte.
    const restoreSession = () => {
        try {
            const raw = localStorage.getItem(SESSION_KEY)
            session.value = raw ? JSON.parse(raw) : null
        } catch { session.value = null }
        // Un profil sans jeton, ou dont le jeton est deja expire (8 h),
        // n'est plus connectable : l'API refuse toute route. On efface
        // aussi le jeton perime pour ne pas provoquer un 401 a chaque
        // rechargement.
        if (session.value && (!getToken() || isTokenExpired())) {
            clearToken()
            session.value = null
            persistSession()
        }
        return session.value
    }

    const persistSession = () => {
        try {
            if (session.value) localStorage.setItem(SESSION_KEY, JSON.stringify(session.value))
            else localStorage.removeItem(SESSION_KEY)
        } catch { /* stockage indisponible : non bloquant */ }
    }

    // Connexion par email + mot de passe — verifie par l'API.
    // Le message d'erreur provient du serveur : « Identifiants
    // incorrects », « Compte bloque », ou « Serveur indisponible »
    // (le dernier cas est distingue : c'est la seule facon pour
    // l'utilisateur de savoir qu'il n'a pas tape de travers, mais
    // que la connexion exige la base en ligne).
    const login = async (email, password) => {
        const result = await apiLogin(email, password)
        if (result.ok !== true) return { ok: false, error: result.error }

        session.value = {
            id: result.user.id,
            nom: result.user.nom,
            email: result.user.email,
            role: result.user.role,
            province: result.user.province,
            etat: result.user.etat
        }
        if (provinceScope(session.value) !== null) {
            STATES.value.province = String(session.value.province)
        }
        persistSession()
        return { ok: true, user: session.value }
    }

    // Confirmation de session au demarrage. Un refus (jeton expire,
    // compte bloque, revoque) ferme la session locale : l'utilisateur
    // est renvoye vers /login par la garde de routes.
    const refreshSession = async () => {
        // Jeton deja expire d'apres l'echeance enregistree au login : le
        // serveur le refuserait, et le navigateur afficherait un 401 rouge
        // a chaque rechargement. On ferme la session locale sans appel
        // reseau. Aucun jeton present (ou un profil orphelin) : idem.
        if (isTokenExpired()) {
            if (session.value || getToken()) {
                clearToken()
                session.value = null
                persistSession()
            }
            return { ok: false }
        }
        if (!session.value) return { ok: false }
        const result = await apiMe()
        if (result.ok !== true) {
            logout()
            return { ok: false, error: result.error }
        }
        session.value = {
            id: result.user.id,
            nom: result.user.nom,
            email: result.user.email,
            role: result.user.role,
            province: result.user.province,
            etat: result.user.etat
        }
        if (provinceScope(session.value) !== null) {
            STATES.value.province = String(session.value.province)
        }
        persistSession()
        return { ok: true, user: session.value, permissions: result.permissions }
    }

    // Deconnexion : le jeton est revoque cote serveur, puis efface
    // localement. La session locale part meme si l'appel echoue —
    // un poste hors ligne ne doit pas rester « connecte » pour autant.
    const logout = () => {
        apiLogout()
        clearToken()
        session.value = null
        STATES.value = {menace_id:'',niveau:'',province:'',entite:'',axe:''}
        persistSession()
    }

    const isLoggedIn = computed(() => session.value != null)
    const role = computed(() => session.value?.role || null)
    const currentUser = computed(() => session.value)

    const can = permission => (ROLE_PERMISSIONS[permission] || []).includes(role.value)
    const roleLabel = r => r ? domainLabel('role', r) : '—'
    const canManageMaster = () => can('users.manage.master')

    return {CONSTANTES, provinces, STATES, loadProvinces, session, restoreSession, login, refreshSession, logout, isLoggedIn, role, currentUser, can, roleLabel, ROLE_ORDER, canManageMaster}
})
