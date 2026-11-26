import { getCollection } from 'astro:content'
export const path = (route='') => import.meta.env.BASE_URL.replace(/\/$/,'') + '/' + route.replace(/^\//,'')
export const posts = async () => (await getCollection('puzzles')).sort((a,b)=>b.data.timestamp-a.data.timestamp)
export const puzzlePath = p => path('puzzles/'+p.id+'/')
