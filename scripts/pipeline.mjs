import fs from 'node:fs'
import {execFileSync} from 'node:child_process'
import {pathToFileURL} from 'node:url'
import {setTimeout as wait} from 'node:timers/promises'
import YAML from 'yaml'
import {marked} from 'marked'
import {parseFragment} from 'parse5'

const folder='src/content/puzzles'
const draft='.run/post.md'
const run=(cmd,...args)=>execFileSync(cmd,args,{encoding:'utf8',timeout:60000}).trim()
const today=()=>new Intl.DateTimeFormat('en-CA',{timeZone:'America/New_York',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date())
const slug=s=>s.normalize('NFKD').replace(/\p{M}/gu,'').toLowerCase().replace(/[^\p{L}\p{N}]+/gu,'-').replace(/^-|-$/g,'')
function read(raw){
 const m=/^---\r?\n([\s\S]*?)\r?\n---[ \t]*\r?\n([\s\S]*)$/.exec(raw)
 if(!m) throw Error('Enclose YAML front matter between --- lines.')
 const data=YAML.parse(m[1])
 if(!data || typeof data!=='object' || Array.isArray(data)) throw Error('Expected front matter fields.')
 return {data,body:m[2],raw}
}
function history(){
 return fs.readdirSync(folder).filter(n=>n.endsWith('.md')).map(n=>read(fs.readFileSync(folder+'/'+n,'utf8'))).sort((a,b)=>String(b.data.timestamp).localeCompare(String(a.data.timestamp)))
}
function inspectMarkdown(md,errors){
 let visible=''
 function visit(n){
  if(n.nodeName==='#text') visible+=' '+n.value
  if(n.tagName && !/^(p|br|em|strong|code|pre|blockquote|ul|ol|li|hr|a|h[2-6]|del|table|thead|tbody|tr|th|td|svg|g|path|rect|circle|ellipse|line|polyline|polygon|text|tspan|title|desc)$/.test(n.tagName)) errors.add('Unsupported tag: '+n.tagName)
  for(const a of n.attrs||[]){
   if(/^on/i.test(a.name)||a.name==='style'||/url\s*\(/i.test(a.value)) errors.add('Unsafe HTML or SVG attribute.')
   if(['href','src'].includes(a.name) && !/^#[\w-]+$/.test(a.value)) errors.add('Use only same-page fragment links in puzzle text.')
  }
  for(const child of n.childNodes||[]) visit(child)
 }
 visit(parseFragment(marked.parse(md)))
 return (visible.match(/[\p{L}\p{N}]+(?:['’/-][\p{L}\p{N}]+)*/gu)||[]).length
}
// Draft fields mirror src/content.config.ts. Only publish adds date, timestamp and model.
export function problems(raw,earlier=[]){
 const errors=new Set()
 let post
 try{post=read(raw)}catch(e){return [e.message]}
 const {data:d,body}=post
 for(const k of Object.keys(d)) if(!['title','teaser','topics','difficulty','requested_focus'].includes(k))errors.add('Unknown field: '+k)
 for(const [key,min,max] of [['title',5,80],['teaser',40,200]]){
  const s=d[key]
  if(typeof s!=='string'||s.trim()!==s||s.length<min||s.length>max||/[\r\n]/.test(s)) errors.add(key+' must be one line of '+min+' to '+max+' characters.')
 }
 if(typeof d.title==='string' && (!slug(d.title)||earlier.some(p=>slug(p.data.title)===slug(d.title))))errors.add('Title needs a unique usable slug.')
 if(!Array.isArray(d.topics)||d.topics.length<1||d.topics.length>3||d.topics.some(t=>typeof t!=='string'||!/^[a-z]+(?:[ -][a-z]+)*$/.test(t)))errors.add('Use one to three lower-case topics.')
 if(![1,2,3].includes(d.difficulty)) errors.add('Difficulty must be 1, 2 or 3.')
 if('requested_focus' in d && typeof d.requested_focus!=='string')errors.add('requested_focus must be text.')
 const headings=[]
 marked.walkTokens(marked.lexer(body),t=>{if(t.type==='heading' && t.depth<=2)headings.push(t.depth+':'+t.text)})
 if(!['2:Hint|2:Solution','2:Hint|2:Solution|2:Go further'].includes(headings.join('|')))errors.add('Use Hint, Solution and optionally Go further in order, with no title heading.')
 const parts=body.split(/^## (?:Hint|Solution|Go further)[ \t]*\r?$/m)
 if(parts.length!==headings.length+1||parts.some(p=>!p.trim()))errors.add('Every section needs its own ## heading and text after it.')
 const count=inspectMarkdown(parts[0],errors), total=inspectMarkdown(body,errors)
 if(count<60||count>400)errors.add('Puzzle must be 60 to 400 words.')
 if(total<150||total>900)errors.add('Post must be 150 to 900 words.')
 return [...errors]
}
async function deploy(sha,id){
 const deadline=Date.now()+360000
 let link='https://github.com/brianjrosenthal/mathpuzzles.brianrosenthal.org/actions/workflows/deploy.yml'
 while(Date.now()<deadline){
  const [r]=JSON.parse(run('gh','run','list','--workflow','deploy.yml','--commit',sha,'--limit','1','--json','status,conclusion,url'))
  if(r){link=r.url;if(r.status==='completed'){
   if(r.conclusion!=='success')throw Error('Deployment '+r.conclusion+' '+link)
   const origin=run('gh','api','repos/brianjrosenthal/mathpuzzles.brianrosenthal.org/pages','--jq','.html_url')
   console.log(origin.replace(/\/$/,'')+'/puzzles/'+id+'/');return
  }}
  await wait(5000)
 }
 throw Error('Deployment exceeded six minutes. '+link)
}
async function main(){
 const [cmd,flag,model]=process.argv.slice(2),past=history()
 if(cmd==='brief'){
  console.log(fs.readFileSync('scripts/prompt.md','utf8'),'\nToday in America/New_York:',today(),'\nEarlier puzzles:')
  for(const {data:d} of past) console.log(JSON.stringify([d.date,d.title,d.topics,d.difficulty,d.teaser,d.requested_focus??null]))
  for(const p of past.slice(0,3))console.log(p.raw)
  console.log('Draft file:',draft);return
 }
 if(cmd!=='check' && !(cmd==='publish'&&flag==='--model'&&model))throw Error('Use brief, check, or publish --model NAME.')
 const raw=fs.existsSync(draft)?fs.readFileSync(draft,'utf8'):''
 const errors=problems(raw,past)
 if(errors.length){console.error('Problems:\n- '+errors.join('\n- '));process.exitCode=2;return}
 if(cmd==='check'){console.log('Draft passes.');return}
 if(run('git','branch','--show-current')!=='main'||run('git','status','--porcelain'))throw Error('Publish from a clean main checkout.')
 const {data,body}=read(raw),id=slug(data.title),file=folder+'/'+id+'.md'
 fs.writeFileSync(file,'---\n'+YAML.stringify({...data,date:today(),timestamp:new Date().toISOString(),model})+'---\n'+body,{flag:'wx'})
 try{execFileSync('npm',['run','build'],{stdio:'inherit',env:{...process.env,SAMPLES:''}})}
 catch(e){fs.unlinkSync(file);throw e}
 run('git','add','--',file);run('git','commit','--only','-m','Puzzle: '+data.title,'--',file)
 const sha=run('git','rev-parse','HEAD')
 run('git','push');fs.unlinkSync(draft);await deploy(sha,id)
}
if(import.meta.url===pathToFileURL(process.argv[1]).href)main().catch(e=>{console.error(e.message);process.exitCode=1})
