/**
 * NUOVO (D41) — compila le schede MCP Apps: un file HTML autonomo (JS e CSS dentro) per ognuna, in public/app/mcp/.
 * Si lancia dopo la build principale (che svuota public/app).
 */
import { build } from 'vite'
import { viteSingleFile } from 'vite-plugin-singlefile'
import { fileURLToPath } from 'node:url'
import { readdirSync, renameSync, rmSync, mkdirSync, existsSync } from 'node:fs'
import { join } from 'node:path'

const here = fileURLToPath(new URL('.', import.meta.url))
const out = fileURLToPath(new URL('../../../public/app/mcp/', import.meta.url))
mkdirSync(out, { recursive: true })
const pages = readdirSync(join(here, 'pages')).filter((f) => f.endsWith('.html'))
for (const page of pages) {
  await build({
    root: join(here, 'pages'),
    logLevel: 'warn',
    plugins: [viteSingleFile({ removeViteModuleLoader: true })],
    build: { outDir: join(here, '.out'), emptyOutDir: true, rollupOptions: { input: join(here, 'pages', page) }, sourcemap: false, minify: true, cssCodeSplit: false, assetsInlineLimit: 100000000 },
  })
  renameSync(join(here, '.out', page), join(out, page))
  console.log('scheda MCP:', page)
}
if (existsSync(join(here, '.out'))) rmSync(join(here, '.out'), { recursive: true, force: true })
