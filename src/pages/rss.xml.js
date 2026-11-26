import {posts,path,puzzlePath} from '../lib/site'
const esc=s=>s.replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;')
export async function GET({site}){const url=p=>esc(new URL(p,site).href)
return new Response('<rss version="2.0"><channel><title>Math Puzzles</title><description>Puzzles by Brian Rosenthal</description><link>'+url(path())+'</link>'+(await posts()).map(p=>'<item><title>'+esc(p.data.title)+'</title><description>'+esc(p.data.teaser)+'</description><link>'+url(puzzlePath(p))+'</link><guid>'+url(puzzlePath(p))+'</guid><pubDate>'+p.data.timestamp.toUTCString()+'</pubDate></item>').join('')+'</channel></rss>',{headers:{'Content-Type':'application/rss+xml'}})}
