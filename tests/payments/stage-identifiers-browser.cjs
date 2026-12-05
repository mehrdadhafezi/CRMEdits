'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
module.exports=async function({playwright,output}){
 const {chromium}=require(playwright);const browser=await chromium.launch({headless:true,args:['--disable-dev-shm-usage']});let checks=0;
 const ok=(v,n)=>{assert(v,n);checks++;};
 try{for(const width of [1440,390]){
  const context=await browser.newContext({viewport:{width,height:1000}});await context.route('**/*',r=>r.abort());const page=await context.newPage();
  await page.setContent('<html dir="rtl"><body><div id="invoice"></div><div id="history"></div><div id="review"></div></body></html>');
  await page.evaluate(()=>{window.jQuery=()=>({on(){return this;}});window.jQuery.ajaxPrefilter=()=>{};window.snReceiptFiles={links:()=>'',urls:()=>[]};});
  await page.addScriptTag({path:path.resolve(__dirname,'../../assets/js/payment-transactions.js')});
  await page.addScriptTag({path:path.resolve(__dirname,'../../assets/js/receipt-review.js')});
  await page.evaluate(()=>{
   const base='12345678',invoice={id:21,invoice_code:base,current_payment_stage:3,display_invoice_code:'87654321',stage_history:{available:true,stages:[{stage_no:1,original_invoice_id:21},{stage_no:3,original_invoice_id:21},{stage_no:3,original_invoice_id:22}]}};
   const rows=[{id:71,transaction_code:'PAY-71',registered_invoice_code:base,stage_no:1,historical_stage_no:1,stage_invoice_code:base+'/1',gateway_order_id:base,is_gateway:true,amount:100,status:'paid',status_label:'پرداخت شده',stage_count:3,proof:{},review:{},actions:{}},
    {id:72,transaction_code:'PAY-72',registered_invoice_code:base,stage_no:1,historical_stage_no:1,stage_invoice_code:base+'/1',gateway_order_id:base+'/1',is_gateway:true,amount:100,status:'failed',status_label:'ناموفق',stage_count:3,proof:{},review:{},actions:{}}];
   window.__identity={invoice,rows};
   document.querySelector('#invoice').innerHTML=snPaymentTransactions.invoiceIdentity(invoice);
   document.querySelector('#history').innerHTML=snPaymentTransactions.render(rows,{pending_amount:0,available_amount:0});
   window.__view={success:true,invoice_code:'87654321',invoice:{id:21,code:base,stage_no:3,display_stage_no:8},totals:{total:300,paid:200,remaining:100,due:100},payments:rows};
   window.fetch=()=>Promise.resolve({json:()=>Promise.resolve(window.__view)});
  });
  ok(await page.locator('#invoice > code').innerText()==='12345678','invoice row retains base code '+width);
  const invoice=await page.locator('#invoice').innerText();ok(invoice.includes('12345678/3')&&invoice.includes('کد خرید مرجع')&&invoice.includes('87654321'),'current stage and shared purchase reference have separate labels '+width);
  const history=await page.locator('#history').innerText();ok(history.includes('PAY-71')&&history.includes('PAY-72')&&history.includes('12345678/1')&&!history.includes('12345678/3'),'historical payment rows retain stage one '+width);
  await page.evaluate(()=>snReceiptReview.mount(document.querySelector('#review'),21,null,71));await page.locator('#review .sn-review-selected').waitFor();
  ok((await page.locator('#review .sn-review-customer h3').innerText()).includes('12345678'),'finance history header uses registered invoice '+width);
  let selected=await page.locator('#review .sn-review-selected').innerText();ok(selected.includes('12345678/1')&&!selected.includes('12345678/3')&&!selected.includes('مرحله 8'),'selected historical payment cannot inherit invoice current/case stage '+width);
  const exact=()=>page.locator('#review .sn-review-bank-grid dt').filter({hasText:'شماره سفارش ثبت‌شدهٔ درگاه'}).locator('xpath=following-sibling::dd[1]').innerText();
  ok(await exact()==='12345678','plain stored order is displayed exactly '+width);
  await page.locator('#review select').selectOption('72');ok(await exact()==='12345678/1','suffixed stored order remains distinct '+width);
  await page.evaluate(()=>{window.__view.payments[1].gateway_order_id='<img src=x onerror="window.__identityXss=1">';return snReceiptReview.mount(document.querySelector('#review'),21,null,72);});
  ok((await exact()).includes('<img')&&await page.evaluate(()=>!window.__identityXss),'gateway order is escaped as text '+width);
  await page.evaluate(()=>{const row=window.__view.payments[1];delete row.gateway_order_id;row.gateway_order_evidence_label='در دادهٔ محلی ثبت نشده';delete row.stage_invoice_code;row.stage_no=0;row.historical_stage_no=0;return snReceiptReview.mount(document.querySelector('#review'),21,null,72);});
  selected=await page.locator('#review .sn-review-selected').innerText();ok(selected.includes('ثبت نشده')&&!selected.includes('مرحله 3')&&!selected.includes('مرحله 8'),'missing historical stage remains explicit '+width);
  ok((await exact()).includes('در دادهٔ محلی ثبت نشده'),'missing recorded order is not regenerated '+width);
  await page.screenshot({path:path.join(output,'stage-identities-'+width+'.png'),fullPage:true});await context.close();
 }
 const result={passed:true,assertions:checks,desktop_mobile:true,component_browser:true,http_transport:'mocked synthetic DTO',synthetic:true,real_provider_calls:0,production_touched:false};fs.writeFileSync(path.join(output,'stage-identifiers-browser.json'),JSON.stringify(result,null,2));return result;
 }finally{await browser.close();}
};
