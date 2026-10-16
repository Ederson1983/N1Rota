import { chromium } from '@playwright/test'
const [,, base, outDir, ...pages] = process.argv
const browser = await chromium.launch({ channel: 'chrome' })
for (const width of [390, 1366]) {
  const page = await browser.newPage({ viewport: { width, height: 900 } })
  await page.goto(base, { waitUntil: 'networkidle' })
  await page.evaluate(() => localStorage.setItem('nissitech:consent:v1', JSON.stringify({ analytics: false, advertising: false, version: 1, decided_at: new Date().toISOString() })))
  for (const p of pages) {
    await page.goto(base + p, { waitUntil: 'networkidle' })
    await page.screenshot({ path: `${outDir}/${p.replace(/\//g, '_') || 'home'}-${width}.png`, fullPage: true })
  }
  await page.close()
}
await browser.close()
