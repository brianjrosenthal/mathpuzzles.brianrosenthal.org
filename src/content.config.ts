import { defineCollection } from 'astro:content'
import { z } from 'astro/zod'
import { glob } from 'astro/loaders'
// Keep the publication format in sync with scripts/pipeline.mjs.
export const collections = { puzzles: defineCollection({
 loader: glob({pattern:'*.md',base:process.env.SAMPLES ? './samples' : './src/content/puzzles'}),
 schema:z.object({title:z.string().min(5).max(80),teaser:z.string().min(40).max(200),topics:z.array(z.string().regex(/^[a-z]+(?:[ -][a-z]+)*$/)).min(1).max(3),difficulty:z.number().int().min(1).max(3),requested_focus:z.string().optional(),date:z.coerce.date(),timestamp:z.coerce.date(),model:z.string()}).strict()
}) }
