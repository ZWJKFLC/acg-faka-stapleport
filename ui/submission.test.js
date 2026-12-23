import test from 'node:test'
import assert from 'node:assert/strict'
import {ZeroAddress} from 'ethers'

const from='0x'+'1'.repeat(40)
const hash='0x'+'a'.repeat(64)

async function scenario(mode) {
  const invoice={id:'one',chainId:78756,token:ZeroAddress,symbol:'USDSP',amount:'1.00',
    address:'0x'+'2'.repeat(40),expiresAt:Date.now()+120000}
  const store=new Map()
  const key='collect:sent:one'
  const stats={sent:0,checks:0,chains:0,accounts:0,mode}
  let tab, busy=false
  globalThis.document={getElementById:id=>tab.elements[id]??={},documentElement:{},querySelectorAll:()=>[]}
  globalThis.location={pathname:'/user/pay/order.202612190000000001.1',hash:'#'+'d'.repeat(64)}
  globalThis.window={addEventListener:(name,fn)=>{tab.events[name]=fn},ethereum:{request:async({method})=>{
    if(method==='eth_chainId') return ++stats.chains===2 && stats.mode==='chain'?'0x38':'0x133a4'
    if(method==='eth_accounts') return ++stats.accounts===2 && stats.mode==='account'?['0x'+'9'.repeat(40)]:[from]
    if(method==='eth_requestAccounts') return [from]
    if(method!=='eth_sendTransaction') throw Error('Unexpected method')
    stats.sent++
    stats.marked=store.get(key)
    if(stats.mode==='reject') throw {code:4001}
    if(stats.mode==='timeout') throw Error('Ambiguous')
    if(stats.mode==='hash') throw {code:4001,transactionHash:hash}
    return hash
  }}}
  Object.defineProperty(globalThis,'navigator',{value:{language:'zh',locks:{
    async request(name,opts,run) {
      assert.equal(name,key)
      assert.equal(opts.ifAvailable,true)
      if(busy) return run(null)
      busy=true
      try {return await run({name})} finally {busy=false}
    }
  }},configurable:true})
  globalThis.localStorage={getItem:k=>store.get(k)??null,setItem:(k,v)=>store.set(k,v),removeItem:k=>store.delete(k)}
  globalThis.setInterval=fn=>{tab.intervals.push(fn);if(tab.intervals.length===2) tab.ready()}
  globalThis.fetch=async()=>{
    stats.checks++
    const state=stats.mode==='received' && stats.checks>=2?'confirming':'pending'
    return {ok:true,json:async()=>({invoice:{...invoice,address:state==='pending'?invoice.address:null},rate:'',state})}
  }
  async function open() {
    tab={elements:{},events:{},intervals:[]}
    const ready=new Promise(resolve=>{tab.ready=resolve})
    await import('./app.js?'+crypto.randomUUID())
    await ready
    await tab.elements.connect.onclick()
    return tab
  }
  return {open,key,store,stats}
}
for (const reason of ['chain','account','reject']) test(reason+' can retry after recheck',async()=>{
  const {open,key,store,stats}=await scenario(reason)
  const first=await open()
  await first.elements.send.onclick()
  assert.equal(stats.sent,reason==='reject'?1:0)
  assert.equal(store.has(key),false)
  assert.equal(stats.checks,3)
  assert.equal(first.elements.active.hidden,false)
  stats.mode='success'
  await first.elements.send.onclick()
  assert.equal(stats.sent,reason==='reject'?2:1)
  assert.match(stats.marked,/^waiting:/)
  assert.equal(store.get(key),hash)
  assert.equal((await open()).elements.active.hidden,true)
})
for (const reason of ['timeout','hash']) test(reason+' cannot resend on refresh',async()=>{
  const {open,key,store,stats}=await scenario(reason)
  const first=await open()
  await first.elements.send.onclick()
  assert.match(store.get(key),/^waiting:/)
  const second=await open()
  assert.equal(second.elements.active.hidden,true)
  await second.elements.send.onclick()
  assert.equal(stats.sent,1)
})
test('two tabs race and only one submits',async()=>{
  const {open,key,store,stats}=await scenario('race')
  const a=await open(), b=await open()
  await Promise.all([a.elements.send.onclick(),b.elements.send.onclick()])
  assert.equal(stats.sent,1)
  assert.equal(store.get(key),hash)
  b.events.storage({key,newValue:hash})
  assert.equal(b.elements.active.hidden,true)
})
test('another payment during verification prevents a request',async()=>{
  const {open,key,store,stats}=await scenario('received')
  const a=await open()
  await a.elements.send.onclick()
  assert.equal(stats.sent,0)
  assert.equal(store.has(key),false)
  assert.equal(a.elements.active.hidden,true)
})
