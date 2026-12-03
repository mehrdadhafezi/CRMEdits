'use strict';
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
module.exports=async function({playwright,jquery,evidence,fixture}){
 const {chromium}=require(playwright),browser=await chromium.launch({headless:true,args:['--no-sandbox']});
 const root=path.resolve(__dirname,'../..');let checks=0;
 const ok=(v,m)=>{assert(v,m);checks++;console.log('PASS '+m);};
 try{
  if(fixture){
   const state=JSON.parse(fs.readFileSync(fixture,'utf8')),origin='http://case-web';
   const contexts={};for(const id of ['1','201','202','anonymous']){
    const ctx=await browser.newContext();contexts[id]=ctx;
    if(id!=='anonymous')await ctx.addCookies([{name:state.actors[id].cookie_name,value:state.actors[id].cookie,url:origin}]);
   }
   const call=async(id,action,fields={},invalid=false)=>{
    const form={action,nonce:invalid?'invalid-synthetic-nonce':(id==='anonymous'?state.anonymous_nonce:state.actors[id].public_nonce),...fields};
    const response=await contexts[id].request.post(origin+'/wp-admin/admin-ajax.php',{form});const text=await response.text();
    try{return JSON.parse(text);}catch(e){throw Error('Non-JSON synthetic '+action+' response: '+text.slice(0,200));}
   };
   const info=(id,code,extra={})=>call(id,'sn_invoice_info',{invoice_code:code,...extra});
   let r=await info('1','SYN-MERGE-101');
   ok(r.success&&r.invoice.transactions.length===9,'actual administrator AJAX sees nine consolidated original events');
   ok(Number(r.invoice.paid_total_amount)===70000000&&Number(r.invoice.remaining_amount)===130000000,'actual AJAX presents seventy received and one hundred thirty outstanding');
   ok(r.invoice.payment_stages.some(s=>Number(s.id)===404&&s.status==='rejected'),'actual AJAX preserves rejected fourth-stage identity and status');
   r=await info('201','SYN-MERGE-101');
   ok(r.success&&r.invoice.transactions.length===6&&r.invoice.transactions.every(p=>Number(p.original_invoice_id)===101),'actual root seller cannot see foreign original receipts');
   r=await info('202','SYN-MERGE-101');ok(!r.success,'actual source seller cannot open canonical seller invoice');
   r=await info('202','SYN-MERGE-103');ok(r.success&&r.invoice.merge.is_source&&r.invoice.transactions.length===1,'actual source seller retains own original history and merge notice');
   r=await info('anonymous','SYN-MERGE-101',{access_token:state.tokens['SYN-MERGE-101']});
   ok(r.success&&r.invoice.transactions.length===9&&!r.invoice.payment_allowed,'valid customer token shows own consolidated history without enabling retired payment');
   r=await info('anonymous','SYN-MERGE-101',{access_token:'wrong-synthetic-token'});ok(!r.success,'wrong public token cannot read merged history');
   r=await call('1','sn_invoice_info',{invoice_code:'SYN-MERGE-101'},true);ok(!r.success,'invalid AJAX nonce is rejected');
   r=await call('1','sn_financial_invoice_details',{invoice_id:101});
   ok(r.success&&r.transactions.length===9&&r.stages.length===7,'actual financial details combine all authorized original histories');
   ok(r.transactions.filter(p=>p.event_kind==='stage_approval').length===1,'administrative approval appears once alongside rejected gateway original');
   r=await call('202','sn_financial_invoice_details',{invoice_id:101});ok(!r.success,'financial detail route does not widen source seller scope');
   r=await call('202','sn_seller_invoices',{q:'SYN-MERGE-103',tab:'all'});
   ok(r.success&&r.invoices.length===1&&r.invoices[0].merge.is_source&&r.invoices[0].status_label.includes('ادغام'),'source alias remains searchable with explicit merge label only in original seller scope');
   r=await call('1','sn_payment_management_state',{invoice_id:103});
   const data=r.data||{};ok(r.success&&data.merge.is_source&&!Object.entries(data.allowed_actions||{}).some(([k,v])=>v&&['register_payment','issue_stage','assign','copy_link','resend_link'].includes(k)),'actual payment management holds every retired source action');
   for(const ctx of Object.values(contexts))await ctx.close();
  }
  for(const width of [1440,390]){
   const context=await browser.newContext({viewport:{width,height:900}});await context.route('**/*',r=>r.abort());const page=await context.newPage(),errors=[];page.on('pageerror',e=>errors.push(e.message));
   await page.setContent('<html dir="rtl"><body><div id="review"></div><div id="transactions"></div></body></html>');
   await page.addScriptTag({path:jquery});await page.addScriptTag({path:path.join(root,'assets/js/public-shell.js')});
   await page.addScriptTag({path:path.join(root,'assets/js/payment-transactions.js')});
   await page.addScriptTag({path:path.join(root,'assets/js/receipt-review.js')});
   await page.evaluate(async()=>{
    window.snAjax={nonce:'synthetic',ajaxurl:'/synthetic'};
    const rows=[{id:0,event_kind:'stage_approval',event_key:'stage-approval:406',original_invoice_code:'SYN-SOURCE',stage_no:1,amount:10,status:'approved',status_label:'تأیید اداری مستند',review:{},actions:{},receipt_urls:[],proof:{}},
     {id:0,event_kind:'stage_approval',event_key:'stage-approval:409',original_invoice_code:'SYN-SECOND',stage_no:2,amount:20,status:'approved',status_label:'تأیید اداری دوم',review:{},actions:{},receipt_urls:[],proof:{}},
     {id:508,event_key:'payment:508',original_invoice_code:'<img src=x onerror="window.__xss=1">',stage_no:4,amount:10,status:'rejected',status_label:'رد شده',review:{},actions:{},receipt_urls:['javascript:alert(1)'],proof:{}}];
    window.fetch=async()=>({json:async()=>({success:true,invoice_code:'SYN-ROOT',invoice:{stage_no:4},payments:rows,totals:{total:200,paid:70,remaining:130,due:0}})});
    await snReceiptReview.mount(document.querySelector('#review'),101);
    document.querySelector('#transactions').innerHTML=snPaymentTransactions.render(rows,{});
   });
   ok(await page.locator('#review select option').count()===3,'stable event keys keep all history choices '+width);
   await page.locator('#review select').selectOption('stage-approval:409');
   ok((await page.locator('.sn-review-selected h4').innerText()).includes('SYN-SECOND'),'distinct virtual approvals remain individually selectable '+width);
   ok((await page.locator('#transactions').innerText()).includes('stage-approval:406')&&!(await page.locator('#transactions').innerText()).includes('PAY-0'),'virtual approval never masquerades as bank transaction zero '+width);
   await page.locator('#review select').selectOption('payment:508');
   ok(!await page.evaluate(()=>Boolean(window.__xss))&&await page.locator('#review img').count()===0,'original invoice labels are escaped and unsafe receipt URLs rejected '+width);
   ok(await page.locator('#review .sn-review-decisions button').count()===0,'retired financial history exposes no approval actions '+width);
   ok(errors.length===0,'history renderer has no browser errors '+width);
   if(evidence){fs.mkdirSync(evidence,{recursive:true});await page.screenshot({path:path.join(evidence,'merge-history-'+width+'.png'),fullPage:true});}
   await page.evaluate(()=>{
    document.body.innerHTML='<div id="sn-invoice-page" data-code="SYN-ROOT"><div id="sn-invoice-detail"><span id="sn-inv-status"></span><div id="sn-payment-stage-history"></div><div id="sn-payment-section"><button id="sn-pay-online"></button></div><p id="sn-inv-paid-msg"></p><input id="sn-inv-code"></div></div>';
    window.snAjax={nonce:'synthetic',ajaxurl:'/synthetic',invoice_token:'old-synthetic-token'};
    window.__invoice={id:101,code:'SYN-ROOT',status:'rejected',payment_plan:'partial',is_staged_payment:true,payment_total_amount:200,paid_total_amount:70,remaining_amount:130,current_due_amount:0,current_payment_stage:4,payment_allowed:false,transactions:[],payment_stages:[{id:404,original_invoice_id:101,original_invoice_code:'SYN-ROOT',stage_no:4,requested_amount:10,status:'rejected'},{id:406,original_invoice_id:103,original_invoice_code:'SYN-SOURCE',stage_no:1,requested_amount:10,status:'approved'}],merge:{is_source:false,canonical_invoice_code:'SYN-ROOT',notice:'سوابق ادغام محفوظ است'}};
    jQuery.post=(url,payload,done)=>{window.__lastPayload=payload;if(payload.action==='sn_invoice_info')done({success:true,invoice:window.__invoice,settings:{},card:{}});return {fail(){return this;},always(fn){fn();return this;}};};
   });
   await page.addScriptTag({path:path.join(root,'assets/js/public-invoice.js')});
   ok((await page.locator('#sn-payment-stage-history').innerText()).includes('SYN-SOURCE/'),'public renderer labels each original stage without renumbering '+width);
   ok(await page.locator('#sn-pay-online').isDisabled()&&!(await page.locator('#sn-payment-section').isVisible()),'public historical canonical link remains read-only '+width);
   await page.evaluate(()=>{window.__invoice.merge.is_source=true;window.__invoice.remaining_amount=0;window.snRefreshInvoiceLive();});
   ok((await page.locator('#sn-inv-paid-msg').innerText()).includes('سوابق ادغام')&&!(await page.locator('#sn-inv-paid-msg').innerText()).includes('کامل تکمیل'),'retired source notice takes priority over a false fully-paid message '+width);
   ok(errors.length===0,'public merge renderer has no browser errors '+width);
   await context.close();
  }
 }finally{await browser.close();}
 return {passed:true,assertions:checks,synthetic:true,production_touched:false,http:Boolean(fixture),desktop_mobile:true};
};
