'use strict';
const assert=require('node:assert/strict');const fs=require('node:fs');const path=require('node:path');
const m=require('../js/malha-v985.js');let n=0;function check(label,fn){fn();console.log('PASS '+label);n++;}
const h=Array(65).fill(null),h0=Array(65).fill(null);Object.assign(h,{3:'CD',5:'Veículo',8:'Rota',9:'Sigla',32:'Cxs',44:'Dia ',45:'Data ',46:'Hora',47:'UF',48:'Cidade',50:'Endereço'});h0[32]='TOTAL';h0[44]='Entrega';
function row(cd,rota,loja,cxs,dia='2F',data=46363,hora=.25){const a=Array(65).fill(null);Object.assign(a,{3:cd,5:'MBR-TRU-FT',8:rota,9:loja,32:cxs,44:dia,45:data,46:hora,47:'SP',48:'São Paulo',49:'Centro',50:'Rua A',51:'1',52:'00000000'});return a;}
check('header exato novo',()=>assert.equal(m.detectar([h0,h]),1));
check('cabeçalho deslocado rejeitado',()=>assert.equal(m.detectar([h0,h.map((v,i)=>i===45?'Outra coluna':v)]),-1));
check('serial de Excel e horário fracionário',()=>{assert.equal(m.dataISO(46365,false),'2026-12-09');assert.equal(m.horaISO(.5833333333333334),'14:00:00');});
check('data e hora invalidas não inventadas',()=>{assert.equal(m.dataISO('2026-02-30',false),'');assert.equal(m.horaISO('24:00'),'');});
check('filtro CD e AG numérica bruta, preserva zero e fração',()=>{const p=m.parse([h0,h,row('FT','R1','A',30.25),row('CD FT','R1','B',0),row('JD','OUTRA','C',1)],'CDFT');assert.equal(p.paradas,2);assert.equal(p.rotas[0].paradas[0].caixas_previstas_original,30.25);assert.equal(p.rotas[0].paradas[1].caixas_previstas_original,0);assert.equal(p.rotas[0].paradas[0].linha,3);});
check('texto ou AG ausente não usa outra coluna',()=>{const p=m.parse([h0,h,row('FT','R1','A','12,5')],'CDFT');assert.equal(p.rotas[0].paradas[0].caixas_previstas_original,null);});
check('nenhum CD diferente do CDFT',()=>assert.throws(()=>m.parse([h0,h,row('FT','R1','A',1)],'CDJD')));
check('linha inválida não é descartada silenciosamente',()=>assert.throws(()=>m.parse([h0,h,row('FT','','A',1)],'CDFT')));
if(process.argv[2]){const x=require('../js/xlsx.full.min.js');const wb=x.read(fs.readFileSync(process.argv[2]),{type:'buffer',cellDates:false});const ws=wb.Sheets['Cadastro de rotas'];const rows=x.utils.sheet_to_json(ws,{header:1,raw:true,defval:null,blankrows:true,range:0});const p=m.parse(rows,'CDFT');check('arquivo real: leitura SheetJS do sistema',()=>{assert.equal(p.rotas.length,521);assert.equal(p.paradas,1132);assert.equal(p.rotas[0].paradas[0].caixas_previstas_original,195.43392321716408);});if(process.argv[3])fs.writeFileSync(process.argv[3],JSON.stringify(p));}
console.log(`${n} verificações aprovadas.`);
