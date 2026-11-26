import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import {problems} from './pipeline.mjs'
const valid=fs.readFileSync('samples/the-ribbon-loop.md','utf8').replace(/^(date|timestamp|model):.*\n/gm,'')
test('sample draft passes',()=>assert.deepEqual(problems(valid),[]))
for(const [label,pattern,value] of [
 ['title','The Ribbon Loop','Hi'],['teaser',/^teaser:.*$/m,'teaser: Short'],['long title','The Ribbon Loop','A'.repeat(81)],['long teaser',/^teaser:.*$/m,'teaser: '+ 'A'.repeat(201)],['topics','[shapes]','[]'],['four topics','[shapes]','[a,b,c,d]'],['difficulty','difficulty: 2','difficulty: 4'],['unknown field','difficulty:','secret: true\ndifficulty:'],['reversed headings','## Hint','## Solution'],['extra heading','## Hint','## Other\n\n## Hint'],['title heading','Mina has','# Title\n\nMina has'],['short puzzle',/Mina has[\s\S]+?## Hint/,'Short?\n\n## Hint'],['long puzzle','Mina has','tile '.repeat(401)],['long post','A rectangle three','tile '.repeat(901)],['short post',/## Hint[\s\S]+/,'## Hint\n\nThink.\n\n## Solution\n\nThree.'],['external link','Mina has','[Mina](https://example.org) has'],...['script','iframe','style','object','embed'].map(t=>[t,'Mina has','<'+t+'></'+t+'> Mina has'])
])test(label,()=>assert.ok(problems(valid.replace(pattern,value)).length))
test('duplicate',()=>assert.ok(problems(valid,[{data:{title:'The Ribbon Loop'}}]).length))
test('inline diagram',()=>assert.deepEqual(problems(valid.replace('## Hint','<svg viewBox="0 0 10 10"><circle cx="5" cy="5" r="2"/></svg>\n\n## Hint')),[]))
