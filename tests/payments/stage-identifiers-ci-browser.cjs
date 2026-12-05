'use strict';
const fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto');
const modulePath=process.env.SN_PLAYWRIGHT_MODULE,output=process.env.SN_APPROVAL_OUTPUT;
if(!modulePath||!output)throw Error('Explicit synthetic identity browser environment required');
const playwright=path.extname(modulePath)?path.dirname(modulePath):modulePath;
require('./stage-identifiers-browser.cjs')({playwright,output}).then(result=>{
 result.version='2.0.250';
 for(const [field,name]of [['model_js_sha256','payment-transactions.js'],['review_js_sha256','receipt-review.js']]){
  result[field]=crypto.createHash('sha256').update(fs.readFileSync(path.resolve(__dirname,'../../assets/js',name))).digest('hex');
 }
 fs.writeFileSync(path.join(output,'stage-identifiers-browser.json'),JSON.stringify(result,null,2));
}).catch(e=>{console.error(e);process.exitCode=1;});
