const fs = require('fs');
const path = require('path');
const root = path.resolve(__dirname, '../../../..');
const local = path.join(root, '.local/f011');
const credentials = JSON.parse(fs.readFileSync(path.join(local, 'demo-credentials.json'), 'utf8').replace(/^\uFEFF/, ''));
const env = Object.fromEntries(fs.readFileSync(path.join(root, 'navigator-app/.env'), 'utf8').split(/\r?\n/)
    .filter(line => line.includes('=')).map(line => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1).replace(/^["']|["']$/g, '')]));
async function api(route, token, body, method = body ? 'POST' : 'GET') {
    const response = await fetch('http://127.0.0.1:8000' + route, {
        method, headers: { Accept: 'application/json', ...(body ? {'Content-Type':'application/json'} : {}), ...(token ? {Authorization:'Bearer '+token}: {}) },
        ...(body ? {body:JSON.stringify(body)} : {}), signal: AbortSignal.timeout(30000),
    });
    const raw = await response.text();
    let data; try { data = JSON.parse(raw); } catch { data = {error:raw.slice(0,500)}; }
    if (!response.ok) throw new Error(`${route}: HTTP ${response.status}: ${JSON.stringify(data).slice(0,700)}`);
    return data;
}
async function sessions() {
    const admin = await api('/int/v1/auth/login', null, {identity:credentials.admin.email,password:credentials.admin.password});
    const driver = await api('/v1/drivers/login', env.FLEETBASE_PLATFORM_TOKEN,
        {identity:credentials.drivers['1'].email,password:credentials.drivers['1'].password});
    fs.writeFileSync(path.join(local,'http-sessions.json'),JSON.stringify({admin,driver},null,2));
    return {admin,driver};
}
module.exports={api,sessions,root,local};
if(require.main===module) sessions().then(async ({admin,driver})=>{
    const orders=await api('/int/v1/orders',admin.token);
    fs.writeFileSync(path.join(local,'demo-orders.json'),JSON.stringify(orders,null,2));
    console.log(JSON.stringify({adminAuthenticated:!!admin.token,driverAuthenticated:!!driver.token,driverId:driver.id,driverInternalId:driver.internal_id,orderResponseKeys:Object.keys(orders)}));
}).catch(e=>{console.error(e.message);process.exitCode=1;});
