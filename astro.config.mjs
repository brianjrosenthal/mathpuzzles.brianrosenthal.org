import { defineConfig } from 'astro/config'
export default defineConfig({ site: process.env.SITE || 'https://mathpuzzles.brianrosenthal.org', base: process.env.BASE || '/', devToolbar:{enabled:false}, cacheDir:process.env.SAMPLES ? './.astro/sample-cache' : './.astro/live-cache' })
