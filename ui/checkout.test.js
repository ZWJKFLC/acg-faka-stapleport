import test from 'node:test'
import assert from 'node:assert/strict'
import {ZeroAddress} from 'ethers'

test('stale checkout blocks copy, signing, and reopening after a receipt', async()=>{
  const elements={}, events={}, intervals=[]
  const invoice={id:'invoice',chainId:78756,token:ZeroAddress,symbol:'USDSP',amount:'1.00',
    address:'0x'+'2'.repeat(40),expiresAt:Date.now()+120000}
  let copies=0, calls=0, sent=0, state='pending', mounted
  const ready=new Promise(resolve=>{mounted=resolve})
  globalThis.document={getElementById:id=>elements[id]??={},documentElement:{},querySelectorAll:()=>[]}
  globalThis.location={pathname:'/user/pay/order.202612190000000001.1'}
  globalThis.window={addEventListener:(name,fn)=>{events[name]=fn},ethereum:{request:async({method})=>{
    if(method==='eth_chainId') return '0x133a4'
    if(method==='eth_sendTransaction') sent++
    return ['0x'+'1'.repeat(40)]
  }}}
  Object.defineProperty(globalThis,'navigator',{value:{clipboard:{writeText:()=>copies++}},configurable:true})
  globalThis.localStorage={getItem:()=>null,setItem:()=>{}}
  globalThis.setInterval=fn=>{intervals.push(fn);if(intervals.length===2) mounted()}
  globalThis.fetch=async()=>{
    calls++
    if(state==='offline') throw Error()
    return {ok:true,json:async()=>({invoice:{...invoice,address:state==='pending'?invoice.address:null},rate:'',state})}
  }
  await import('./app.js')
  await ready
  assert.equal(elements.active.hidden,false)
  assert.equal(calls,1)
  state='offline'
  await elements.copy.onclick()
  assert.equal(calls,2)
  assert.equal(copies,0)
  assert.equal(elements.active.hidden,true)
  state='pending'
  await intervals[1]()
  assert.equal(elements.active.hidden,false)
  events.pagehide()
  assert.equal(elements.active.hidden,true)
  await intervals[1]()
  await elements.connect.onclick()
  state='confirming'
  await elements.send.onclick()
  assert.equal(sent,0)
  assert.equal(elements.active.hidden,true)
  state='pending'
  await intervals[1]()
  assert.equal(elements.active.hidden,true)
})
