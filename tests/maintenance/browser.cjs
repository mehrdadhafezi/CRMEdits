// HTTP and RTL UI checks against a disposable, internal-network synthetic site.
const fs = require('node:fs');
module.exports = async function run({playwright, evidence, phase}) {
  const {chromium, request} = require(playwright);
  const fixture = JSON.parse(fs.readFileSync(`${evidence}/private-fixture.json`));
  const secret = JSON.parse(fs.readFileSync(`${evidence}/private-state.json`));
  const origin = 'http://maintenance-web';
  if (!fixture.page_url.startsWith(origin + '/') || !['before-callback','after-callback'].includes(phase)) throw Error('Wrong synthetic target');
  let assertions = [];
  function ok(value, label) { if (!value) throw Error(label); assertions.push(label); console.log('PASS '+label); }
  const contexts = [];
  async function actor(name) {
    const c = await request.newContext({baseURL:origin,maxRedirects:0}); contexts.push(c);
    if (name) { const a=fixture.actors[name]; await c.storageState();
      await c.dispose();contexts.pop();
      const authenticated = await request.newContext({baseURL:origin,maxRedirects:0,storageState:{cookies:[{name:a.cookie_name,value:a.cookie,domain:'maintenance-web',path:'/',expires:-1,httpOnly:true,secure:false,sameSite:'Lax'}],origins:[]}});
      contexts.push(authenticated);return authenticated;
    } return c;
  }
  const browser = await chromium.launch({headless:true,args:['--disable-dev-shm-usage']});
  try {
    const admin = await browser.newContext({viewport:{width:1250,height:950}});
    const page = await admin.newPage();
    if(phase==='before-callback') {
      await page.goto(origin+'/wp-login.php');
      await page.locator('#user_login').fill('synthetic_admin'); await page.locator('#user_pass').fill(secret.admin_password);
      await Promise.all([page.waitForNavigation(),page.locator('#wp-submit').click()]);
      ok(!page.url().includes('wp-login.php'), 'administrator login through actual WordPress entry');
    } else await admin.addCookies(JSON.parse(fs.readFileSync(`${evidence}/private-admin-cookies.json`)));
    async function settings(query='') {
      const response=await page.goto(origin+'/wp-admin/admin.php?page=sn-maintenance'+query);
      ok(response.status()===200,'administrator maintenance settings reachable');
    }
    async function operation(form) {
      const nonce=await page.locator('input[name="_wpnonce"]').first().inputValue();
      const res=await admin.request.post(origin+'/wp-admin/admin-post.php',{form:{action:'sn_maintenance_save',_wpnonce:nonce,...form},maxRedirects:0});
      ok(res.status()===302,'authorized settings operation '+form.operation);await settings();
    }
    const anon=await actor();
    const allowed=await actor('allowed');
    const denied=await actor('denied');
    const customer=await actor('customer');
    const seller=await actor('seller');
    const invoice='/?invoice_code=SYN-MAINTENANCE&invoice=SYN-MAINTENANCE&access_token=SYNTHETIC-MAINTENANCE-TOKEN';
    if(phase==='before-callback') {
      let res=await anon.get(fixture.page_url);ok(res.status()===200&&(await res.text()).includes('SYNTHETIC_PROTECTED_CONTENT'),'mode off preserves anonymous page');
      await settings('&user_search='+fixture.actors.allowed.id);
      ok(await page.getByText('افزودن به افراد مجاز',{exact:true}).count()===1,'search selects an existing individual');
      await Promise.all([page.waitForNavigation(),page.getByText('افزودن به افراد مجاز',{exact:true}).click()]);
      ok(await page.getByText('حذف از فهرست',{exact:true}).count()===1,'selected user persisted by actual form');
      res=await admin.request.post(origin+'/wp-admin/admin-post.php',{form:{action:'sn_maintenance_save',operation:'settings',enabled:'1'},maxRedirects:0});
      ok(res.status()===403,'administrator settings require valid nonce');
      await operation({operation:'settings',enabled:'1',message:'توقف آزمایشی <script>window.syntheticXss=1</script>'});
      await page.screenshot({path:`${evidence}/maintenance-admin.png`,fullPage:true});
      for(const [name,client] of [['anonymous',anon],['same-role finance',denied],['customer',customer],['seller',seller]]) {
        res=await client.get(fixture.page_url);
        const body=await res.text();ok(res.status()===503&&!body.includes('SYNTHETIC_PROTECTED_CONTENT'),name+' old session blocked at page');
        ok(res.headers()['retry-after']==='300'&&/no-cache|no-store/.test(res.headers()['cache-control']||''),name+' maintenance is not cacheable');
        res=await client.get(invoice);ok(res.status()===503,name+' public invoice token blocked');
        res=await client.get('/wp-admin/admin.php?page=sn-invoices');ok(res.status()===503,name+' admin route blocked');
        res=await client.post('/wp-admin/admin-ajax.php',{form:{action:'sn_maintenance_test_probe'}});
        ok(res.status()===503&&(await res.json()).code==='sn_maintenance',name+' AJAX blocked');
        res=await client.get('/?rest_route=/wp/v2/pages');ok(res.status()===503&&(await res.json()).code==='sn_maintenance',name+' REST blocked');
      }
      for(const url of ['/?rest_route=/not-a-real-route','/wp-json/not-a-real-route','/?page_id='+fixture.page_id+'&sn_callback=1&invoice_id=0','/wp-admin/admin.php?page=sn-mis&sn_callback=1&invoice_id='+fixture.invoice_id,'/wp-login.php?action=register']) {
        res=await anon.get(url);ok(res.status()===503,'unlisted cannot bypass '+url.split('?')[0]);
      }
      res=await anon.post('/xmlrpc.php',{data:'<?xml version="1.0"?><methodCall><methodName>system.listMethods</methodName></methodCall>',headers:{'Content-Type':'text/xml'}});
      const xml=await res.text();ok(res.status()===503&&!xml.includes('system.listMethods'),'XML-RPC POST cannot expose methods');
      res=await anon.post('/wp-admin/admin-ajax.php?sn_callback=1&invoice_id='+fixture.invoice_id,{form:{action:'sn_maintenance_test_probe'}});
      ok(res.status()===503,'callback flag cannot exempt AJAX action');
      res=await allowed.get(fixture.page_url);let body=await res.text();
      ok(res.status()===200&&body.includes('SYNTHETIC_PROTECTED_CONTENT'),'selected finance retains original page access');
      const nonce=body.match(/id="synthetic-nonce">([^<]+)/)[1];
      res=await allowed.post('/wp-admin/admin-ajax.php',{form:{action:'sn_maintenance_test_probe',nonce}});
      ok(res.status()===200&&(await res.json()).data.id===fixture.actors.allowed.id,'selected finance authenticated AJAX and nonce work');
      res=await allowed.post('/wp-admin/admin-ajax.php',{form:{action:'sn_maintenance_test_probe',nonce:'invalid'}});
      ok(res.status()===403,'selected finance does not bypass original nonce');
      res=await allowed.post('/wp-admin/admin-post.php',{form:{action:'sn_maintenance_save',operation:'settings',enabled:'0'}});
      ok(res.status()===403,'allowlist does not grant maintenance administration');
      for(const action of ['sn_customer_portal_send_otp','sn_customer_portal_verify_otp']) {
        res=await anon.post('/wp-admin/admin-ajax.php',{form:{action,phone:'09120000000',nonce:'invalid',challenge:fixture.otp_challenge,code:'123456'}});ok(res.status()===403,'existing OTP nonce required '+action);
        res=await anon.post('/wp-admin/admin-ajax.php',{form:{action,phone:'09120000000',nonce:fixture.otp_nonce,challenge:fixture.otp_challenge,code:'123456'}});ok(res.status()===503&&(await res.json()).code==='sn_maintenance','unselected OTP target denied before SMS or session '+action);
      }
      res=await anon.get(fixture.login_url);ok(res.status()===200,'existing CRM login page remains reachable for sign-in');
      for(const name of ['allowed','denied']) {
        const login=await actor();const a=fixture.actors[name];
        const financial=await actor();res=await financial.post('/wp-admin/admin-post.php',{form:{action:'sn_financial_login',phone:a.login,password:a.password}});ok(res.status()===(name==='allowed'?302:503),'existing finance login '+name);
        ok((await financial.storageState()).cookies.some(c=>c.name.startsWith('wordpress_logged_in_'))===(name==='allowed'),'existing finance session '+name);
        res=await login.post('/wp-admin/admin-post.php',{form:{action:'sn_unified_login',phone:a.login,password:a.password}});
        ok(res.status()===(name==='allowed'?302:503),'native staff login '+name);
        const state=await login.storageState();ok(state.cookies.some(c=>c.name.startsWith('wordpress_logged_in_'))===(name==='allowed'),'native staff session '+name);
        const wp=await actor();await wp.get('/wp-login.php');
        res=await wp.post('/wp-login.php',{form:{log:a.login,pwd:a.password,'wp-submit':'Log In',testcookie:'1',redirect_to:fixture.page_url}});
        const text=await res.text();ok(name==='allowed'?res.status()===302:text.includes('توقف آزمایشی'),'WordPress authenticate '+name);
        ok((await wp.storageState()).cookies.some(c=>c.name.startsWith('wordpress_logged_in_'))===(name==='allowed'),'WordPress session '+name);
      }
      const blockedPage=await browser.newPage({viewport:{width:390,height:844}});
      await blockedPage.goto(fixture.page_url);ok(!(await blockedPage.evaluate(()=>Boolean(window.syntheticXss))),'maintenance message is escaped');
      await blockedPage.screenshot({path:`${evidence}/maintenance-mobile.png`,fullPage:true});await blockedPage.close();
      fs.writeFileSync(`${evidence}/private-admin-cookies.json`,JSON.stringify(await admin.cookies()));
    } else {
      const callback=`/?sn_callback=1&invoice_id=${fixture.invoice_id}&sn_gateway=zibal&sn_stage=1&trackId=97531001&success=1`;
      for(let attempt=0;attempt<2;attempt++) {
        const res=await anon.get(callback);ok(res.status()===302,'existing verified callback/replay '+attempt);
        ok(!(await anon.storageState()).cookies.some(c=>c.name.startsWith('wordpress_logged_in_')),'callback does not sign in an unselected customer');
        ok((await anon.get(res.headers().location)).status()===503,'callback destination remains protected');
      }
      await settings();await operation({operation:'remove',user_id:String(fixture.actors.allowed.id)});
      ok((await allowed.get(fixture.page_url)).status()===503,'removal blocks already-open selected session immediately');
      await operation({operation:'settings',message:'CRM در حال نگهداری است.'});
      for(const client of [anon,allowed,denied,customer,seller]) {
        const res=await client.get(fixture.page_url);ok(res.status()===200&&(await res.text()).includes('SYNTHETIC_PROTECTED_CONTENT'),'disable restores original access');
      }
    }
    await admin.close();
    fs.writeFileSync(`${evidence}/browser-${phase}.json`,JSON.stringify({passed:true,assertions:assertions.length,checks:assertions,synthetic:true,phase}));
  } finally {for(const c of contexts)await c.dispose();await browser.close();}
};
