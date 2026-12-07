const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const root = path.resolve(__dirname,'..');
const source = fs.readFileSync(path.join(root,'js/app.js'),'utf8');
const nodes = {'gantt-veic-head':{},'gantt-veic-body':{}};
const window={APP_SESSION:{sigla_cd:'CDFT',perfil_acesso:'admin'},addEventListener(){}};
const document={readyState:'loading',addEventListener(){},getElementById:id=>nodes[id]};
const ctx=vm.createContext({window,document,console});
vm.runInContext(source+'\nthis.subject=app;',ctx);const app=ctx.subject;
const base={id:1,id_rota:'TESTE01',id_veiculo_db:10,id_motorista_db:20,data_escala:'2090-12-13',horario_saida:'23:45:00',duracao_estimada_hs:2,veiculo_carregamento:30,veiculo_setup:60,status_escala:'Prevista'};
const data={inicio:'2090-12-13',fim:'2090-12-19',escalas:[base],paradas:[],veiculos:[{id:10,placa:'QA12345',status:'Disponivel'}],pendencias:[]};
const tests={
 'recorte da carga e viagem antes da meia-noite':()=>{const t=app._intervalosEscalaNoDia(base,'2090-12-13');assert.equal(t.carregamento.width,30/14.4);assert.equal(t.rota.width,15/14.4);assert.equal(t.setup,null)},
 'continuação e setup no dia seguinte':()=>{const t=app._intervalosEscalaNoDia(base,'2090-12-14');assert.equal(t.rota.left,0);assert.equal(t.rota.width,105/14.4);assert.equal(t.setup.width,60/14.4)},
 'matriz semanal com 7 réguas e barras nas duas datas':()=>{app.renderGanttVeiculos(data);const h=nodes['gantt-veic-head'].innerHTML,b=nodes['gantt-veic-body'].innerHTML;assert.equal((h.match(/mb-week-ruler/g)||[]).length,7);assert.equal((b.match(/frota-week-rota/g)||[]).length,2);assert.equal((b.match(/frota-week-carga/g)||[]).length,1);assert.equal((b.match(/frota-week-setup/g)||[]).length,1);assert.match(b,/abrirTrocaVeiculoPorId\(1\)/)},
 'conflito real separado em trilhas':()=>{const p={id:5,tipo_parada:'Manutencao',data_inicio:'2090-12-14 01:00:00',data_fim:'2090-12-14 02:00:00',motivo:'Teste'};const h=app._timelineFrotaSemanal({escalas:[base],paradas:[p]},'2090-12-14',10,true,'2090-12-01','2090-12-01 00:00:00');assert.equal((h.match(/is-overlap/g)||[]).length,2);assert.match(h,/top:48px/);assert.match(h,/abrirModalParadaVeiculo\(10,5\)/)},
 'contiguidade sem falso conflito':()=>{const p={id:5,tipo_parada:'Manutencao',data_inicio:'2090-12-14 02:45:00',data_fim:'2090-12-14 03:00:00'};const h=app._timelineFrotaSemanal({escalas:[base],paradas:[p]},'2090-12-14',10,true,'2090-12-01','2090-12-01 00:00:00');assert.doesNotMatch(h,/is-overlap/)},
 'perfil consulta sem ações':()=>{const h=app._timelineFrotaSemanal({escalas:[base],paradas:[]},'2090-12-14',10,false,'2090-12-01','2090-12-01 00:00:00');assert.doesNotMatch(h,/onclick=/)},
 'pendência sem motorista aparece e não oferece atribuição direta':()=>{app.renderGanttVeiculos({...data,pendencias:[{...base,id:99,id_veiculo_db:null,id_motorista_db:null,id_rota:'SEM_MOT'}]});assert.match(nodes['gantt-veic-body'].innerHTML,/Sem motorista/);assert.doesNotMatch(nodes['gantt-veic-body'].innerHTML,/abrirTrocaVeiculoPorId\(99/)},
 'escape de conteúdo vindo do servidor':()=>{const h=app._timelineFrotaSemanal({escalas:[{...base,id_rota:'<script>alert(1)</script>'}],paradas:[]},'2090-12-14',10,true,'2090-12-01','2090-12-01 00:00:00');assert.doesNotMatch(h,/<script>/);assert.match(h,/&lt;script&gt;/)}
};
for(const [name,run] of Object.entries(tests)){run();console.log('PASS '+name)}
