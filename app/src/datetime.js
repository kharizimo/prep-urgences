// ---------------------------------------------------------------
// FUSEAUX HORAIRES — stockage GMT (UTC) → affichage local
// ---------------------------------------------------------------
//  detectTimezone()       : fuseau local = { zone, offset, offsetMinutes }
//                            (récupéré au démarrage — cf. bootstrap)
//  nowUTC()            : timestamp GMT pour create_at / update_at
//  utcToLocal(utc)     : convertit une chaîne GMT en Date locale
//  formatDateLocal()   : date simple locale (jj/mm/aaaa)
//  formatDateTimeLocal(): date + heure locale (jj/mm/aaaa hh:mm:ss)
//  formatTimeLocal()   : heure locale (hh:mm:ss)
//  localDateStamp()    : horodatage local pour noms de fichiers (aaaa-mm-jj)
//  localFileStamp()    : horodatage local horodaté pour noms de fichiers
//  nowUTCISO()         : ISO GMT complet (métadonnées d'export, etc.)
// ---------------------------------------------------------------

const pad = n => String(n).padStart(2, '0')

// Fuseau horaire local : stockage en GMT, affichage en local.
// Retourne { zone, offset, offsetMinutes } :
//   zone          : IANA (ex. "Africa/Lubumbashi", "Europe/Paris", "")
//   offset        : décalage GMT lisible (ex. "+02:00", "-05:00")
//   offsetMinutes : décalage en minutes (positif à l'EST de GMT)
export const detectTimezone = () => {
    const now = new Date()
    const offsetMinutes = -now.getTimezoneOffset()
    const sign = offsetMinutes >= 0 ? '+' : '-'
    const abs = Math.abs(offsetMinutes)
    const zone = Intl.DateTimeFormat().resolvedOptions().timeZone || ''
    return {
        zone,
        offset: `${sign}${pad(Math.floor(abs / 60))}:${pad(abs % 60)}`,
        offsetMinutes
    }
}

export const nowUTC = () => new Date().toISOString().slice(0, 19) + 'Z'

export const nowUTCISO = () => new Date().toISOString()

export const utcToLocal = utc => {
    if (!utc) return null
    const d = new Date(String(utc).endsWith('Z') || String(utc).includes('+')
        ? String(utc)
        : String(utc).replace(' ', 'T') + 'Z')
    return Number.isNaN(d.getTime()) ? null : d
}

export const formatDateLocal = value => {
    const d = value instanceof Date ? value : utcToLocal(value)
    if (!d) return ''
    return `${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${d.getFullYear()}`
}

export const formatDateTimeLocal = (value, locale = 'fr-FR') => {
    const d = value instanceof Date ? value : utcToLocal(value)
    if (!d) return ''
    return d.toLocaleString(locale)
}

export const formatTimeLocal = (value, locale = 'fr-FR') => {
    const d = value instanceof Date ? value : utcToLocal(value)
    if (!d) return ''
    return d.toLocaleTimeString(locale)
}

export const localDateStamp = (value = new Date()) => {
    const d = value instanceof Date ? value : new Date(value)
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

export const localFileStamp = (value = new Date()) => {
    const d = value instanceof Date ? value : new Date(value)
    return `${localDateStamp(d)}_${pad(d.getHours())}-${pad(d.getMinutes())}-${pad(d.getSeconds())}`
}
