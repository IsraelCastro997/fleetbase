const fs=require('fs');
const path=require('path');
const {api,sessions,root,local}=require('./http-session.cjs');
global.WebSocket=undefined;
const sc=require(path.join(root,'fleetbase/socket/node_modules/socketcluster-client'));
const {memoryAuthEngine,withTimeout,trySubscribe}=require(path.join(root,'fleetbase/socket/test/helpers'));
const sockets=[];
const received=[];
async function connect(jwt,label){
    const socket=sc.create({hostname:'127.0.0.1',port:38000,secure:false,path:'/socketcluster/',
        autoReconnect:false,authEngine:memoryAuthEngine(jwt),wsOptions:{headers:{Origin:'http://127.0.0.1:8080'}}});
    sockets.push(socket);
    await withTimeout(socket.listener('connect').once(),10000,label+' connect');
    if(socket.authState!=='authenticated')await socket.authenticate(jwt);
    return socket;
}
async function listen(socket,name,label){
    const result=await trySubscribe(socket,name,10000);
    if(!result.ok) throw Error('Subscription denied: '+name);
    (async()=>{for await(const value of result.channel){received.push({client:label,channel:name,event:value?.event,data:value?.data});}})().catch(()=>{});
}
async function waitEvent(label,fragment){
    const start=Date.now();
    while(Date.now()-start<15000){
        if(received.some(x=>x.client===label && String(x.event).includes(fragment)))return;
        await new Promise(r=>setTimeout(r,50));
    }
    throw Error(label+' did not receive '+fragment);
}
(async()=>{
    const {admin,driver}=await sessions();
    const adminJwt=await api('/int/v1/socket/token',admin.token,{});
    const driverJwt=await api('/v1/socket/token',driver.token,{});
    const adminClaims=JSON.parse(Buffer.from(adminJwt.token.split('.')[1],'base64url'));
    const driverSocket=await connect(driverJwt.token,'driver');
    const consoleSocket=await connect(adminJwt.token,'console');
    await listen(driverSocket,'driver.'+driver.id,'driver');
    await listen(consoleSocket,'company.'+adminClaims.cid,'console');
    const foreign=await trySubscribe(driverSocket,'driver.driver_foreign_f011',10000);
    if(foreign.ok)throw Error('Driver read another driver channel');
    const outside=await trySubscribe(driverSocket,'company.dfbc0a12-7f07-43cf-8be5-195c7000403e',10000);
    if(outside.ok)throw Error('Cross-company channel allowed');
    if(process.argv.includes('--smoke')) {
        await api('/v1/drivers/'+driver.id+'/track',driver.token,{latitude:22.6001,longitude:-103.8901,heading:90,speed:0},'PATCH');
        await waitEvent('console','driver.location_changed');
        await waitEvent('driver','driver.location_changed');
        driverSocket.disconnect();
        const restored=await connect(driverJwt.token,'reconnected-driver');
        await listen(restored,'driver.'+driver.id,'reconnected-driver');
        await api('/v1/drivers/'+driver.id+'/track',driver.token,{latitude:22.6002,longitude:-103.8901,heading:90,speed:0},'PATCH');
        await waitEvent('reconnected-driver','driver.location_changed');
        const result={result:'PASS',source:'Laravel simulated location after socket dependency update',
            foreignDriverDenied:!foreign.ok,foreignCompanyDenied:!outside.ok,reconnect:true,
            received:received.map(({client,channel,event})=>({client,channel,event}))};
        fs.writeFileSync(local+'/realtime-smoke-results.json',JSON.stringify(result,null,2));
        console.log(JSON.stringify(result));
        return;
    }
    const orders=await api('/int/v1/orders',admin.token);
    const order=orders.orders.find(o=>o.internal_id==='F011-DEMO-PENDIENTE');
    if(process.argv.includes('--finish')) {
        if(!order || order.status!=='shopping') throw Error('Finish mode requires the identified F011 demo order at shopping');
        await api('/v1/drivers/'+driver.id+'/track',driver.token,{latitude:22.6001,longitude:-103.8901,heading:90,speed:0},'PATCH');
        await waitEvent('console','driver.location_changed');
        await waitEvent('driver','driver.location_changed');
        const photo=fs.readFileSync(local+'/synthetic-proof.png').toString('base64');
        const ticket=await api('/v1/orders/'+order.public_id+'/capture-photo',driver.token,{photos:[photo],data:{activity_code:'purchased'}});
        await api('/v1/orders/'+order.public_id+'/update-activity',driver.token,{activity:{code:'purchased'},proof:ticket.id??ticket.data?.id},'PATCH');
        driverSocket.disconnect();
        const reconnected=await connect(driverJwt.token,'reconnected-driver');
        await listen(reconnected,'driver.'+driver.id,'reconnected-driver');
        await api('/v1/orders/'+order.public_id+'/update-activity',driver.token,{activity:{code:'enroute'}},'PATCH');
        const delivery=await api('/v1/orders/'+order.public_id+'/capture-photo',driver.token,{photos:[photo],data:{activity_code:'completed'}});
        await api('/v1/orders/'+order.public_id+'/update-activity',driver.token,{activity:{code:'completed'},proof:delivery.id??delivery.data?.id},'PATCH');
        await waitEvent('console','completed');
        await waitEvent('reconnected-driver','completed');
        const final=await api('/int/v1/orders',admin.token);
        if(final.orders.find(o=>o.public_id===order.public_id)?.status!=='completed') throw Error('Completion was not persisted');
        const result={result:'PASS',source:'Laravel HTTP operations, simulated coordinates and synthetic proof',
            foreignDriverDenied:!foreign.ok,foreignCompanyDenied:!outside.ok,reconnect:true,order:order.public_id,
            received:received.map(({client,channel,event})=>({client,channel,event}))};
        fs.writeFileSync(local+'/realtime-finish-results.json',JSON.stringify(result,null,2));
        console.log(JSON.stringify(result));
        return;
    }
    if(!order || order.status!=='created')throw Error('Use a fresh pending F011 demo order');
    await api('/int/v1/orders/dispatch',admin.token,{order:order.uuid},'PATCH');
    await waitEvent('console','dispatched');
    // The driver receives the native OrderPing broadcast only when matching finds them.
    await api('/v1/orders/'+order.public_id+'/start',driver.token,{assign:driver.id});
    await waitEvent('driver','started');
    await waitEvent('console','started');
    await api('/v1/orders/'+order.public_id+'/update-activity',driver.token,{activity:{code:'at_store'}},'PATCH');
    const result={result:'PASS',source:'Laravel domain operations, not manual publish',
        foreignDriverDenied:!foreign.ok,foreignCompanyDenied:!outside.ok,order:order.public_id,
        received:received.map(({client,channel,event})=>({client,channel,event}))};
    fs.writeFileSync(local+'/realtime-results.json',JSON.stringify(result,null,2));
    console.log(JSON.stringify(result));
})().catch(e=>{fs.writeFileSync(local+'/realtime-failure.txt',e.message);console.error(e.message);process.exitCode=1;})
    .finally(()=>{for(const s of sockets)s.disconnect();});
