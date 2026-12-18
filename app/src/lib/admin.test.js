import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { CHECKS, DETAIL_PHRASES, detailText, duration, etaText, health, progress } from './admin.js'

// Lockstep with the doctor: its check ids live in PHP (lib/Ops/Doctor.php) and the labels here in JS, and no import
// crosses the two languages, so the ids are read out of the doctor source the way lint.test.js reads sources.
const doctorIds = [...new Set([...readFileSync('lib/Ops/Doctor.php', 'utf8').matchAll(/\$this->check\('([a-z_]+)'/g)].map((m) => m[1]))]
// Second lockstep, same source: every outcome the doctor can report as not ok rides on a `code:` literal, and the
// Spanish phrases for them live here. The page shows no detail at all for a code with no phrase, never the English
// detail, so this pairing is what keeps the administration page Spanish.
const doctorCodes = [...new Set([...readFileSync('lib/Ops/Doctor.php', 'utf8').matchAll(/code:[^'\n]*'([a-z_]+)'/g)].map((m) => m[1]))]

// A check row exactly as Doctor::run() returns it for a paused instance, the code key set only when passed, so
// the no-code branch under test sees the key absent.
const pausedCheck = (code) => ({
	id: 'paused', status: 'warn', detail: 'reading is paused: occ buscador:resume',
	...(code !== undefined && { code }),
})

describe('admin helpers', () => {
	it('the worst check decides the headline', () => {
		expect(health([{ status: 'ok' }, { status: 'warn' }]).id).toBe('warn')
		expect(health([{ status: 'ok' }, { status: 'fail' }, { status: 'warn' }]).id).toBe('fail')
		expect(health([]).label).toBe('Sano')
	})

	it('speaks of durations in plain Spanish', () => {
		expect(duration(600)).toBe('menos de una hora')
		expect(duration(5 * 3600)).toBe('unas 5 horas')
		expect(duration(3 * 86400)).toBe('unos 3 días')
		expect(duration(null)).toBeNull()
	})

	it('explains every estimate state', () => {
		expect(etaText({ state: 'done' })).toBe('Al día')
		expect(etaText({ state: 'paused' })).toBe('Lectura en pausa')
		expect(etaText({ state: 'unknown' })).toContain('Calculando')
		expect(etaText({ state: 'ok', eta_seconds: 7200 })).toBe('Tiempo estimado: unas 2 horas')
		expect(etaText({ state: 'window_closed', opens_in_seconds: 7200 })).toContain('se reanuda')
	})

	it('computes progress from indexed and waiting counts', () => {
		expect(progress({ indexed: 38 }, { text: { remaining: 62 } })).toBe(38)
		expect(progress({}, { text: { remaining: 0 } })).toBe(100)
	})

	it('labels every check id the doctor can emit', () => {
		// The count guards the lockstep: reading no id at all would make the filter below pass on its own.
		expect(doctorIds.length).toBeGreaterThan(0)
		const unlabelled = doctorIds.filter((id) => typeof CHECKS[id] !== 'string' || CHECKS[id] === '')
		expect(unlabelled).toEqual([])
	})

	it('words every non-ok outcome the doctor can produce in Spanish', () => {
		// The count guards the lockstep: reading no code at all would make the filters below pass on their own.
		expect(doctorCodes.length).toBeGreaterThan(0)
		const unphrased = doctorCodes.filter((code) => typeof DETAIL_PHRASES[code] !== 'function')
		expect(unphrased).toEqual([])
		const dead = Object.keys(DETAIL_PHRASES).filter((code) => !doctorCodes.includes(code))
		expect(dead).toEqual([])
	})

	it('words the detail of a not-ok check in Spanish, never the English one', () => {
		expect(detailText(pausedCheck('reading_paused')))
			.toBe('La lectura está en pausa; puedes reanudarla con el botón «Reanudar lectura».')
		// An outcome the map does not know shows no detail at all, so no English sentence reaches the page.
		expect(detailText(pausedCheck('brand_new_outcome'))).toBeNull()
		expect(detailText(pausedCheck())).toBeNull()
	})

	it('fills every number the doctor sends into the Spanish detail', () => {
		const schema = { code: 'schema_mismatch', values: { found: 11, expected: 12 } }
		const outbox = { code: 'outbox_stuck', values: { parked: 2, old: 0 } }
		const worker = { code: 'worker_stale', values: { jobs: 3, seconds: 900 } }
		expect(detailText(schema)).toContain('11')
		expect(detailText(schema)).toContain('12')
		expect(detailText({ code: 'worker_never_connected', values: { jobs: 3 } })).toContain('3')
		expect(detailText(worker)).toContain('3')
		expect(detailText(worker)).toContain('900')
		expect(detailText(outbox)).toContain('2')
		expect(detailText(outbox)).toContain('0')
		expect(detailText({ code: 'permission_backlog_age', values: { seconds: 7200 } })).toContain('7200')
		expect(detailText({ code: 'reconciliation_stale', values: { hours: 40 } })).toContain('40')
		expect(detailText({ code: 'vector_index_missing', values: { generations: 1 } })).toContain('1')
		expect(detailText({ code: 'vector_failures', values: { files: 2 } })).toContain('2')
	})

	it('counts in Spanish singular and plural', () => {
		expect(detailText({ code: 'outbox_stuck', values: { parked: 1, old: 0 } })).toContain('1 cambio detenido')
		expect(detailText({ code: 'outbox_stuck', values: { parked: 2, old: 0 } })).toContain('2 cambios detenidos')
		expect(detailText({ code: 'reconciliation_stale', values: { hours: 1 } })).toContain('hace 1 hora')
		expect(detailText({ code: 'reconciliation_stale', values: { hours: 40 } })).toContain('hace 40 horas')
	})
})
