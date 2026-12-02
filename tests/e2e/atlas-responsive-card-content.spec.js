// @ts-check
/**
 * ATLAS responsive-card content geometry pin (cuc-vis-r49).
 * Card-transformed rows must keep field content, badges, atomic timestamps,
 * and primary links inside their own cell/card at phone/tablet widths. The
 * original defect squeezed titles into per-letter stacks and let nowrap badges
 * cross the card boundary while only action buttons were measured.
 */
import { test, expect } from '@playwright/test';
import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

const SURFACES = ['/apps/customercheck/companies', '/apps/customercheck/money', '/apps/customercheck/today'];
const WIDTHS = [320, 375, 640, 700, 768, 1024, 1280];
const OUT_DIR = process.env.CUC_RESPONSIVE_CARD_PROOF_DIR || 'test-results/responsive-card-content';

async function measureCards(page) {
	return await page.evaluate(() => {
		const out = [];
		for (const [tableIndex, wrap] of Array.from(document.querySelectorAll('.table-container')).entries()) {
			const table = wrap.querySelector('table.crm-table--responsive, table');
			if (!table) continue;
			const wr = wrap.getBoundingClientRect();
			const rows = Array.from(table.querySelectorAll('tbody tr')).slice(0, 8);
			for (const [rowIndex, row] of rows.entries()) {
				for (const [cellIndex, td] of Array.from(row.querySelectorAll('td')).entries()) {
					const r = td.getBoundingClientRect();
					if (r.width <= 0 || r.height <= 0) continue;
					const rec = {
						tableIndex,
						rowIndex,
						cellIndex,
						label: td.getAttribute('data-label') || '',
						cellOutside: r.left < wr.left - 1 || r.right > wr.right + 1,
						badgeOutside: 0,
						atomicSplit: 0,
						perLetter: 0,
						className: td.className || '',
						flexDirection: '',
						labelFlexBasis: null,
						labelMinWidth: null,
						labelToContentGap: null,
						verticalVoid: false,
					};
					for (const badge of Array.from(td.querySelectorAll('.crm-badge'))) {
						const br = badge.getBoundingClientRect();
						if (br.left < r.left - 1 || br.right > r.right + 1) rec.badgeOutside++;
					}
					for (const el of Array.from(td.querySelectorAll('time, .crm-badge, .crm-num, .crm-amount'))) {
						const er = el.getBoundingClientRect();
						const cs = getComputedStyle(el);
						const font = parseFloat(cs.fontSize) || 13;
						const line = parseFloat(cs.lineHeight) || font * 1.2;
						const text = (el.textContent || '').trim();
						// Atomic labels/timestamps may wrap as a whole unit below the
						// label, but must not fracture one token across lines.
						const lineBoxes = el.getClientRects ? el.getClientRects().length : 1;
						if (text && !/\s/.test(text) && (lineBoxes > 1 || er.height > line * 2.4)) rec.atomicSplit++;
						if (er.right > r.right + 1 || er.left < r.left - 1) rec.badgeOutside++;
					}
					for (const el of Array.from(td.querySelectorAll('a.crm-table-link, td strong, td b'))) {
						const er = el.getBoundingClientRect();
						const cs = getComputedStyle(el);
						const font = parseFloat(cs.fontSize) || 13;
						const line = parseFloat(cs.lineHeight) || font * 1.2;
						const lines = er.height / Math.max(line, 1);
						// A one-glyph-per-line stack is extremely narrow and tall;
						// ordinary wrapping stays several glyphs wide or few lines.
						const primaryText = (el.textContent || '').trim();
						if (primaryText.length >= 8 && lines > 2.2 && er.width < font * 2.8) rec.perLetter++;
					}
					const cellCs = getComputedStyle(td);
					rec.flexDirection = cellCs.flexDirection;
					if (cellCs.display === 'flex' && cellCs.flexDirection === 'column') {
						const beforeCs = getComputedStyle(td, '::before');
						const basis = beforeCs.flexBasis;
						rec.labelFlexBasis = basis;
						rec.labelMinWidth = beforeCs.minWidth;
						if (basis !== 'auto' && (!basis.endsWith('px') || parseFloat(basis) > 32)) rec.verticalVoid = true;
						const visibleChildren = Array.from(td.children).filter((el) => {
							const er = el.getBoundingClientRect();
							return er.width > 0 && er.height > 0;
						});
						if (visibleChildren.length > 0) {
							const gap = visibleChildren[0].getBoundingClientRect().top - r.top;
							rec.labelToContentGap = Number(gap.toFixed(2));
							if (gap > 64) rec.verticalVoid = true;
						}
					}
					out.push(rec);
				}
			}
		}
		return out;
	});
}

test.describe('responsive card content geometry', () => {
	for (const surface of SURFACES) {
		for (const width of WIDTHS) {
			test(`${surface} content stays inside cards at ${width}px`, async ({ page }) => {
				await page.setViewportSize({ width, height: width < 500 ? 700 : 900 });
				await page.goto(surface, { waitUntil: 'domcontentloaded' });
				await expect(page.locator('#app-content.crm-app')).toBeVisible({ timeout: 30_000 });
				await expect(page.locator('.table-container tbody tr').first()).toBeVisible({ timeout: 30_000 });
				const rows = await measureCards(page);
				expect(rows.length, 'rendered card cells must exist for geometry measurement').toBeGreaterThan(0);
				if (width >= 640 && width < 769) {
					expect(rows.filter((r) => r.flexDirection === 'column').length, `column-direction card cells must be measured at ${width}px`).toBeGreaterThan(0);
				}
				const bad = rows.filter((r) => r.cellOutside || r.badgeOutside || r.atomicSplit || r.perLetter || r.verticalVoid);
				const surfaceName = surface.split('/').filter(Boolean).pop() || 'surface';
				mkdirSync(OUT_DIR, { recursive: true });
				const stem = `${surfaceName}-${width}`;
				writeFileSync(join(OUT_DIR, `${stem}.json`), JSON.stringify({ surface, width, rows, bad }, null, 2));
				await page.locator('.table-container').first().evaluate((el) => el.scrollIntoView({ block: 'start', inline: 'nearest' }));
				await page.screenshot({ path: join(OUT_DIR, `${stem}.png`), fullPage: false });
				expect(bad, `content overflow/per-letter/vertical-void geometry at ${width}px`).toEqual([]);
			});
		}
	}
});
