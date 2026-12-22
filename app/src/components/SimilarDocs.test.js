// SPDX-License-Identifier: AGPL-3.0-or-later
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('../api.js', () => ({ api: { similar: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (p, params = {}) => p.replace(/\{(\w+)\}/g, (_, k) => params[k]) }))
const { api } = await import('../api.js')
const { default: SimilarDocs } = await import('./SimilarDocs.vue')

const similar = (id) => ({ file_id: id, title: `Norma ${id}.pdf`, path: '/Equipo/Normas' })
const click = async (w) => { await w.get('button').trigger('click'); await flushPromises() }

beforeEach(() => vi.resetAllMocks())

describe('SimilarDocs', () => {
	it('lists the neighbors as links in Spanish only after the action', async () => {
		api.similar.mockResolvedValue({ status: 'ok', hits: [similar(2), similar(3)] })
		const w = mount(SimilarDocs, { props: { fileId: 1 } })
		expect(w.find('ul').exists()).toBe(false)
		await click(w)
		expect(api.similar).toHaveBeenCalledWith(1)
		expect(w.get('ul').attributes('aria-label')).toBe('Documentos similares')
		expect(w.findAll('li a').map((a) => a.text())).toEqual(['Norma 2.pdf', 'Norma 3.pdf'])
		expect(w.findAll('li a')[0].attributes('href')).toContain('/f/2')
	})
})
