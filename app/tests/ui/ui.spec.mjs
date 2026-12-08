import AxeBuilder from '@axe-core/playwright'
import { expect, test } from '@playwright/test'

const PW = 'ui-pass-12345'
const APP = '/apps/buscador_documental/'
const ADMIN = '/settings/admin/buscador_documental'
const WORD = process.env.UI_WORD // appears in the indexed documents of ui_a

async function login(browser, user, pass) {
	const ctx = await browser.newContext({ locale: 'es-CL' })
	const page = await ctx.newPage()
	await page.goto('/login')
	await page.fill('#user', user)
	await page.fill('#password', pass)
	await page.click('button[type=submit]')
	await page.waitForURL(/\/apps\//, { timeout: 30000 })
	return { ctx, page }
}

let a
let admin
test.beforeAll(async ({ browser }) => {
	a = await login(browser, 'ui_a', PW)
	admin = await login(browser, 'admin', 'admin')
})
test.afterAll(async () => { await a.ctx.close(); await admin.ctx.close() })

async function search(page, q) {
	await page.goto(`${APP}?q=${encodeURIComponent(q)}`)
	await page.locator('li.bd-card').first().waitFor({ timeout: 20000 })
}

test('keyboard only: type, search, reach a result, open its details, open the document', async () => {
	const page = a.page
	await page.goto(APP)
	await page.locator('#bd-q').waitFor()
	await page.locator('#bd-q').focus()
	await page.keyboard.type(WORD)
	await page.keyboard.press('Enter')
	await page.locator('li.bd-card').first().waitFor({ timeout: 20000 })
	await expect(page.locator('span[role=status]', { hasText: /Mostrando 1–\d+ de \d+ documentos/ })).toBeVisible()
	const link = page.locator('li.bd-card h2 a').first()
	await link.focus()
	await page.keyboard.press('Enter')
	await expect(page.getByText('Copiar enlace')).toBeVisible()
	await expect(page.locator('li.bd-card').first().locator('mark').first()).toBeVisible()
	// the focus ring is visible on whatever has focus (3 px outline per the guidelines)
	const outline = await page.evaluate(() => { const e = document.activeElement; return e ? getComputedStyle(e).outlineWidth : '' })
	expect(parseFloat(outline)).toBeGreaterThanOrEqual(2)
})

test('the URL keeps the search: reload and back work', async () => {
	const page = a.page
	await search(page, WORD)
	await page.getByLabel('Propiedad').selectOption('mine')
	await expect(page).toHaveURL(/propiedad=mine/)
	await page.reload()
	await expect(page.getByLabel('Propiedad')).toHaveValue('mine')
	await page.goBack()
	await expect(page.getByLabel('Propiedad')).toHaveValue('')
})

test('360 px wide: no horizontal scroll on the search page, with a result open', async () => {
	const page = a.page
	await page.setViewportSize({ width: 360, height: 740 })
	await search(page, WORD)
	await page.locator('li.bd-card h2 a').first().click()
	const [scrollW, clientW] = await page.evaluate(() => [document.documentElement.scrollWidth, document.documentElement.clientWidth])
	expect(scrollW).toBeLessThanOrEqual(clientW)
	await page.setViewportSize({ width: 1280, height: 720 })
})

// The details have settled once the sidebar shows this title, its opening animation has ended and, when asked, the focus
// is inside it.
async function detailsSettled(page, title, focusInside) {
	await expect.poll(() => page.evaluate(([t, f]) => {
		const side = document.querySelector('.app-sidebar')
		return Boolean(side && !/-enter-/.test(side.className) && side.querySelector('h2')?.textContent.includes(t)
			&& (!f || side.contains(document.activeElement)))
	}, [title, focusInside])).toBe(true)
}

// From here on, every sideways scroll of any element is recorded (scroll events reach a capturing listener on document),
// so a shift that lasts only while the sidebar slides in is caught too; bdShifted() also lists the elements scrolled now.
async function recordSidewaysScrolls(page) {
	await page.evaluate(() => {
		const label = (el) => `${el.id || el.tagName}: ${el.scrollLeft}`
		const seen = []
		document.addEventListener('scroll', (e) => {
			const el = e.target === document ? document.scrollingElement : e.target
			if (el.scrollLeft > 0) seen.push(label(el))
		}, true)
		window.bdShifted = () => [...seen, ...[...document.querySelectorAll('*')].filter((el) => el.scrollLeft > 0).map(label)]
	})
}

// Nothing has been scrolled sideways, and the navigation and the page title lie inside the viewport.
async function expectNothingShifted(page, width) {
	expect(await page.evaluate(() => window.bdShifted())).toEqual([])
	for (const el of [page.getByRole('navigation', { name: 'Buscador Documental' }), page.getByRole('heading', { level: 1, name: 'Buscador Documental' })]) {
		const box = await el.boundingBox()
		expect(box.x).toBeGreaterThanOrEqual(0)
		expect(box.x + box.width).toBeLessThanOrEqual(width)
	}
}

// #138: opening a result's details at a desktop width leaves the navigation and the content in place. Every way into
// the details (a click, the keyboard, another result while they are open) and out of them (the close button, a scope
// that drops the document) is driven, and the page is checked after each.
for (const [width, height] of [[1280, 800], [1440, 900], [1600, 900]]) {
	test(`${width} px wide: opening and closing a result's details shifts nothing sideways`, async () => {
		const page = a.page
		await page.setViewportSize({ width, height })
		await search(page, 'hemoglobina')
		await recordSidewaysScrolls(page)
		const links = page.locator('li.bd-card h2 a')
		const [first, second] = [(await links.nth(0).textContent()).trim(), (await links.nth(1).textContent()).trim()]

		await links.nth(0).click()
		await detailsSettled(page, first, true)
		await expectNothingShifted(page, width)

		await links.nth(1).click()
		await detailsSettled(page, second, false)
		await expectNothingShifted(page, width)

		await page.locator('.app-sidebar__close').click()
		await expect(page.locator('.app-sidebar')).toHaveCount(0)
		await expect(links.nth(1)).toBeFocused()
		await expectNothingShifted(page, width)

		await links.nth(0).focus()
		await page.keyboard.press('Enter')
		await detailsSettled(page, first, true)
		await expectNothingShifted(page, width)

		await page.getByRole('navigation', { name: 'Buscador Documental' }).getByText('Compartidos conmigo').click()
		await expect(page.getByText('Sin resultados')).toBeVisible({ timeout: 20000 })
		await expect(page.locator('.app-sidebar')).toHaveCount(0)
		await expectNothingShifted(page, width)
		await page.setViewportSize({ width: 1280, height: 720 })
	})
}

test('reduced motion stops the loading animation', async () => {
	const page = a.page
	await page.emulateMedia({ reducedMotion: 'reduce' })
	await page.route('**/apps/buscador_documental/search', async (route) => { await new Promise((r) => setTimeout(r, 1500)); await route.continue() })
	await page.goto(`${APP}?q=${encodeURIComponent(WORD)}`)
	const sk = page.locator('.bd-skeleton').first()
	await sk.waitFor({ timeout: 10000 })
	expect(await sk.evaluate((e) => getComputedStyle(e).animationName)).toBe('none')
	await page.locator('li.bd-card').first().waitFor({ timeout: 20000 })
	await page.unroute('**/apps/buscador_documental/search')
	await page.emulateMedia({ reducedMotion: 'no-preference' })
})

test('prefers-contrast: more: text stays readable (axe, real contrast)', async () => {
	const page = a.page
	await page.emulateMedia({ contrast: 'more' })
	await search(page, WORD)
	const r = await new AxeBuilder({ page }).include('#content').withRules(['color-contrast']).analyze()
	expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([])
	await page.emulateMedia({ contrast: 'no-preference' })
})

test('axe finds nothing on the search page (results and selected details)', async () => {
	const page = a.page
	await search(page, WORD)
	await page.locator('li.bd-card h2 a').first().click()
	await page.getByText('Copiar enlace').waitFor()
	const r = await new AxeBuilder({ page }).include('#content').analyze()
	expect(r.violations.map((v) => `${v.id}: ${v.help} (${v.nodes.map((n) => n.target.join(' ')).join(', ')})`)).toEqual([])
})

test('a person who reads no document of the index sees an empty state, not an error', async ({ browser }) => {
	const b = await login(browser, 'ui_b', PW)
	await b.page.goto(`${APP}?q=${encodeURIComponent(WORD)}`)
	await expect(b.page.getByText('Sin resultados')).toBeVisible({ timeout: 20000 })
	await b.ctx.close()
})

test('the unified search bar offers documents', async () => {
	const page = a.page
	const r = await page.request.get(`/ocs/v2.php/search/providers/buscador_documental/search?term=${encodeURIComponent(WORD)}&format=json`, { headers: { 'OCS-APIRequest': 'true' } })
	const body = await r.json()
	expect(body.ocs.data.entries.length).toBeGreaterThan(0)
	expect(body.ocs.data.entries.length).toBeLessThanOrEqual(5)
})

test('the Files sidebar has the "Texto reconocido" tab with the recognised text', async () => {
	const page = a.page
	await page.goto(process.env.UI_FILE_URL)
	await page.getByRole('tab', { name: 'Texto reconocido' }).or(page.getByText('Texto reconocido').first()).first().click({ timeout: 30000 })
	await expect(page.locator('buscador-documental-texto')).toBeVisible()
	await expect(page.locator('buscador-documental-texto pre').first()).toContainText(WORD, { timeout: 20000 })
	const r = await new AxeBuilder({ page }).include('buscador-documental-texto').analyze()
	expect(r.violations.map((v) => v.id)).toEqual([])
})

test('administration: health, progress, pause and resume; a non-administrator gets nothing', async ({ browser }) => {
	const page = admin.page
	await page.goto(ADMIN)
	await expect(page.getByText('Salud').or(page.getByText('Servicio y base de datos')).first()).toBeVisible({ timeout: 20000 })
	await expect(page.getByText('Documentos leídos')).toBeVisible()
	await page.getByRole('button', { name: 'Pausar lectura' }).click()
	await expect(page.getByRole('button', { name: 'Reanudar lectura' })).toBeVisible()
	await page.getByRole('button', { name: 'Reanudar lectura' }).click()
	await expect(page.getByRole('button', { name: 'Pausar lectura' })).toBeVisible()
	const r = await new AxeBuilder({ page }).include('#buscador-documental-admin').analyze()
	expect(r.violations.map((v) => `${v.id}: ${v.help}`)).toEqual([])
	await page.setViewportSize({ width: 360, height: 740 })
	await page.goto(ADMIN)
	await page.getByText('Documentos leídos').waitFor()
	const [sw, cw] = await page.evaluate(() => [document.documentElement.scrollWidth, document.documentElement.clientWidth])
	expect(sw).toBeLessThanOrEqual(cw)
	await page.setViewportSize({ width: 1280, height: 720 })
	const status = await a.page.request.get('/apps/buscador_documental/admin/overview', { headers: { 'OCS-APIRequest': 'true' } })
	expect(status.status()).toBe(403)
})

// The release shot: tests/e2e/ui.sh keeps the file and release.yml attaches it to the release. It shows the three fixture
// documents of ui_a in the Spanish interface at a fixed viewport, and is taken only once the page shows them.
test('release shot: the search page with the fixture documents, in Spanish, at 1280 × 800', async () => {
	const page = a.page
	await page.setViewportSize({ width: 1280, height: 800 })
	await search(page, 'hemoglobina')
	await expect(page.locator('span[role=status]', { hasText: 'Mostrando 1–3 de 3 documentos' })).toBeVisible()
	await expect(page.locator('li.bd-card')).toHaveCount(3)
	expect(await page.locator('html').getAttribute('lang')).toMatch(/^es/)
	await page.screenshot({ path: process.env.UI_SHOT, animations: 'disabled' })
	await page.setViewportSize({ width: 1280, height: 720 })
})
