// Plain-language labels for the administration page. Nothing here is a model, vendor or internal table name.
export const REASONS = {
	encrypted: 'Protegido con contraseña',
	too_large: 'Demasiado grande',
	corrupt: 'Dañado',
	unsupported: 'Formato no admitido',
	ocr_failed: 'No se pudo leer el texto',
	timeout: 'Tardó demasiado',
	internal: 'Error interno',
	unsafe: 'Archivo no seguro',
	server_encrypted: 'Cifrado en el servidor',
}

// For a sentence: "No se pudo leer el documento: <phrase>."
export const REASON_PHRASES = {
	encrypted: 'está protegido con contraseña',
	too_large: 'es demasiado grande',
	corrupt: 'está dañado',
	unsupported: 'su formato no es admitido',
	ocr_failed: 'no se pudo reconocer su texto',
	timeout: 'tardó demasiado en leerse',
	internal: 'falló la lectura; puedes pedir que se vuelva a leer',
	unsafe: 'parece peligroso',
	server_encrypted: 'está cifrado en el servidor',
}

export const CHECKS = {
	schema: 'Versión de la base de datos',
	database_roles: 'Permisos de la base de datos',
	worker_role_limits: 'Límites del servicio de lectura',
	extension_unaccent: 'Búsqueda sin tildes',
	worker_secret: 'Clave del servicio de lectura',
	exclusion_tag: 'Etiqueta de exclusión',
	server_encryption: 'Cifrado en el servidor',
	paused: 'Lectura de documentos',
	worker_alive: 'Servicio de lectura',
	background_jobs: 'Tareas en segundo plano',
	outbox: 'Cola de cambios',
	permission_backlog: 'Permisos al día',
	reconciliation: 'Revisión periódica',
	embedding_endpoint: 'Servicio de búsqueda por significado',
	vector_index: 'Índice de búsqueda por significado',
	vector_failures: 'Documentos sin lectura por significado',
	night_window: 'Horario de lectura',
}

export const STATUS = { ok: 'Correcto', warn: 'Atención', fail: 'Falla' }

/** "2 tareas", "1 tarea": a count with the noun it pluralizes. */
const count = (n, one, many) => `${n} ${n === 1 ? one : many}`

// The Spanish detail of a check the doctor reports as not ok, one entry per outcome code it emits, filled with the
// values the doctor sends. A code with no entry shows no detail at all, never the English sentence.
export const DETAIL_PHRASES = {
	schema_mismatch: (v) => `La base de datos quedó en la versión ${v.found} y se esperaba la ${v.expected}; activa de nuevo la aplicación para que se aplique la migración.`,
	db_role_missing: () => 'Falta un rol de la base de datos.',
	worker_role_unbounded: () => 'El rol del servicio de lectura no está acotado: fíjale CONNECTION LIMIT, statement_timeout y temp_file_limit, como pide la guía de instalación.',
	extension_missing: () => 'Falta la extensión unaccent: ejecuta CREATE EXTENSION unaccent en la base de datos.',
	worker_secret_short: () => 'La clave del servicio de lectura no está configurada o mide menos de 32 caracteres.',
	exclusion_tag_missing: () => 'Falta la etiqueta de exclusión: no se puede excluir ninguna carpeta mientras no exista; occ tag:add rag-excluded public la crea.',
	server_encryption_on: () => 'El cifrado del servidor está activado: los archivos que cifra quedan sin leer, así que su contenido no aparece en el buscador.',
	reading_paused: () => 'La lectura está en pausa; puedes reanudarla con el botón «Reanudar lectura».',
	worker_never_connected: (v) => `Hay ${count(v.jobs, 'tarea', 'tareas')} en espera y nunca se ha conectado el servicio de lectura.`,
	worker_stale: (v) => `Hay ${count(v.jobs, 'tarea', 'tareas')} en espera y el servicio de lectura se vio por última vez hace ${v.seconds} segundos.`,
	background_jobs_mode: (v) => `Las tareas en segundo plano van en modo ${v.mode}; usa Cron: las tareas del buscador necesitan su presupuesto de tiempo.`,
	outbox_stuck: (v) => `Hay ${count(v.parked, 'cambio detenido', 'cambios detenidos')} tras varios fallos y ${v.old} con más de una hora.`,
	permission_backlog_age: (v) => `El cambio de permisos más antiguo lleva ${v.seconds} segundos pendiente.`,
	reconciliation_never: () => 'La revisión periódica nunca ha terminado.',
	reconciliation_stale: (v) => `La última revisión periódica terminó hace ${count(v.hours, 'hora', 'horas')}.`,
	night_window_invalid: () => 'La base de datos no entiende el horario de lectura ni su zona horaria: se ignora y el trabajo pesado corre a cualquier hora; defínelo de nuevo con occ buscador:window set.',
	embedding_unconfigured: () => 'Falta la dirección del servicio de búsqueda por significado.',
	embedding_model_changed: () => 'El modelo de la búsqueda por significado cambió desde que se registró el perfil: los vectores se mezclarían; registra el perfil de nuevo.',
	embedding_model_missing: () => 'El servicio de búsqueda por significado ya no tiene el modelo del perfil.',
	embedding_unreachable: () => 'El servicio de búsqueda por significado no respondió: la búsqueda por significado pasa a buscar solo con palabras.',
	vector_index_missing: (v) => `Hay ${count(v.generations, 'generación sin', 'generaciones sin')} el índice de búsqueda por significado: las búsquedas tendrían que recorrerlo todo; occ buscador:profile refresh lo construye.`,
	vector_failures: (v) => `Hay ${count(v.files, 'documento cuya lectura por significado se abandonó', 'documentos cuya lectura por significado se abandonó')}; occ buscador:profile refresh --retry-failed los reintenta.`,
}

/** The Spanish detail of a not-ok check, or null when its outcome code has no phrase (never the English detail). */
export function detailText(check) {
	const phrase = DETAIL_PHRASES[check?.code]
	return phrase ? phrase(check.values ?? {}) : null
}

/** The worst status of a list of checks decides the headline. */
export function health(checks) {
	if (checks.some((c) => c.status === 'fail')) return { id: 'fail', label: 'Requiere atención' }
	if (checks.some((c) => c.status === 'warn')) return { id: 'warn', label: 'Con avisos' }
	return { id: 'ok', label: 'Sano' }
}

/** "unos 2 días", "unas 5 horas", "menos de una hora" from seconds; null when there is no estimate. */
export function duration(seconds) {
	if (seconds === null || seconds === undefined) return null
	if (seconds < 3600) return 'menos de una hora'
	const h = Math.round(seconds / 3600)
	if (h < 48) return `unas ${h} horas`
	return `unos ${Math.round(h / 24)} días`
}

/** One line for an estimate object from the status report. */
export function etaText(eta) {
	switch (eta?.state) {
	case 'done': return 'Al día'
	case 'paused': return 'Lectura en pausa'
	case 'window_closed': return eta.opens_in_seconds ? `Fuera de horario; se reanuda en ${duration(eta.opens_in_seconds)}` : 'Fuera de horario'
	case 'unknown': return 'Calculando el tiempo estimado…'
	case 'ok': return `Tiempo estimado: ${duration(eta.eta_seconds)}`
	default: return ''
	}
}

/** Progress of the text lane in percent, from what is indexed and what is still waiting. */
export function progress(states, eta) {
	const done = states?.indexed ?? 0
	const todo = eta?.text?.remaining ?? 0
	return done + todo === 0 ? 100 : Math.floor((done / (done + todo)) * 100)
}
