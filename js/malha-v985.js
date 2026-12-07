/* V98.5: leitura da nova estrutura de CDFT. Diagnostico, nunca publica. */
(function(root, factory) {
    const api = factory();
    if (typeof module === 'object' && module.exports) module.exports = api;
    else root.MalhaV985 = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function() {
    'use strict';
    const str = v => String(v ?? '').trim();
    const norm = v => str(v).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toUpperCase();
    const cols = { cd:3, categoria:5, rota:8, loja:9, cxs:32, dia:44, data:45, hora:46, uf:47, cidade:48, bairro:49, endereco:50, numero:51, cep:52 };
    function detectar(rows) {
        return rows.slice(0, 8).findIndex((r,i) => i>0 && norm(r[3])==='CD' && norm(r[5])==='VEICULO' && norm(r[8])==='ROTA' && norm(r[9])==='SIGLA' && norm(r[32])==='CXS' && norm(rows[i-1][32])==='TOTAL' && norm(rows[i-1][44])==='ENTREGA' && norm(r[44])==='DIA' && norm(r[45])==='DATA' && norm(r[46])==='HORA' && norm(r[47])==='UF' && norm(r[48])==='CIDADE' && norm(r[50])==='ENDERECO');
    }
    function dataISO(v, date1904) {
        if (typeof v==='number' && Number.isFinite(v) && v>=1 && v<=2958465 && Number.isInteger(v)) {
            if (!date1904 && v===60) return '';
            const epoch = Date.UTC(date1904?1904:1899, date1904?0:11, date1904?1:30);
            const ms = epoch + (v+(!date1904&&v<60?1:0))*86400000;
            const d = new Date(ms); return Number.isFinite(d.getTime()) ? d.toISOString().slice(0,10) : '';
        }
        const s=str(v); let m=s.match(/^(\d{4})-(\d{2})-(\d{2})$/);
        if (!m) { const b=s.match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/); if(b)m=[b[0],b[3],b[2].padStart(2,'0'),b[1].padStart(2,'0')]; }
        if (!m) return '';
        const iso=m.slice(1).join('-'); const d=new Date(iso+'T00:00:00Z');
        return Number.isFinite(d.getTime())&&d.toISOString().slice(0,10)===iso ? iso : '';
    }
    function horaISO(v) {
        if(typeof v==='number'&&Number.isFinite(v)&&v>=0&&v<1){const s=Math.round(v*86400);if(s>=86400)return '';return [Math.floor(s/3600),Math.floor(s/60)%60,s%60].map(n=>String(n).padStart(2,'0')).join(':');}
        const m=str(v).match(/^(\d{1,2}):([0-5]\d)(?::([0-5]\d))?$/);return m&&Number(m[1])<24?`${m[1].padStart(2,'0')}:${m[2]}:${m[3]||'00'}`:'';
    }
    function parse(rows, cd, date1904=false) {
        if(norm(cd)!=='CDFT') throw new Error('Este layout foi homologado para leitura do CDFT apenas.');
        const h=detectar(rows);if(h<0)throw new Error('Cabeçalho novo não reconhecido. Confira D/F/I/J/AG/AS/AT/AU e AV–BA.');
        const map=new Map(); let paradas=0;const problemas=[];
        for(let i=h+1;i<rows.length;i++){
            const r=rows[i]||[];if(!['FT','CDFT','CD FT'].includes(norm(r[cols.cd])))continue;
            const id=norm(r[cols.rota]); const sigla=norm(r[cols.loja]);
            if(!/^[A-Z0-9_-]{1,50}$/.test(id)||!sigla){problemas.push(`Linha ${i+1}: rota ou loja inválida.`);continue;}
            const raw=r[cols.cxs];const cxs=typeof raw==='number'&&Number.isFinite(raw)&&raw>=0&&raw<=1000000?raw:null;
            const p={sigla,data:dataISO(r[cols.data],date1904),hora:horaISO(r[cols.hora]),endereco:[r[cols.endereco],r[cols.numero],r[cols.bairro],r[cols.cidade],r[cols.cep]].map(str).filter(Boolean).join(', '),categoria_veiculo:norm(r[cols.categoria]),dia_entrega:norm(r[cols.dia]),caixas_previstas_original:cxs,linha:i+1};
            if(!map.has(id))map.set(id,{id,paradas:[]});map.get(id).paradas.push(p);paradas++;
        }
        if(problemas.length)throw new Error(`${problemas.length} linha(s) CDFT sem identificação: ${problemas.slice(0,10).join(' ')}`);
        if(!map.size||map.size>1500||paradas>10000)throw new Error('Quantidade de rotas/paradas fora do limite.');
        return {rotas:[...map.values()],paradas};
    }
    async function mostrar(app, parsed) {
        const dlg=document.getElementById('modal-malha-v985');
        if(!dlg)throw new Error('Atualize os arquivos da V98.5 e recarregue a página.');
        const run=String((Number(dlg.dataset.malhaRun)||0)+1);dlg.dataset.malhaRun=run;
        const status=dlg.querySelector('[data-malha-status]'), resumo=dlg.querySelector('[data-malha-resumo]'), body=dlg.querySelector('tbody'), baixar=dlg.querySelector('[data-malha-download]'), busca=dlg.querySelector('[data-malha-busca]'), filtro=dlg.querySelector('[data-malha-filtro]');
        status.textContent='Conferindo programação, offload, cache e escalas vinculadas. Nenhuma escrita.';resumo.textContent='';body.replaceChildren();baixar.disabled=true;baixar.onclick=null;busca.value='';filtro.value='todas';busca.oninput=null;filtro.onchange=null;
        if(!dlg.open)dlg.showModal();
        try{
            const payload=JSON.stringify({diagnostico_malha_v985:true,validar_apenas:true,rotas:parsed.rotas});
            if(new TextEncoder().encode(payload).length>5*1024*1024)throw new Error('Planilha excede o limite de 5 MB de dados normalizados.');
            const res=await fetch(`${app.API_URL}/rotas/importar_excel`,{method:'POST',headers:{'Content-Type':'application/json'},body:payload});
            const d=await res.json();if(dlg.dataset.malhaRun!==run)return;if(!res.ok||d.status!=='sucesso'||d.somente_leitura!==true)throw new Error(d.msg||`HTTP ${res.status}`);
            status.textContent='Diagnóstico concluído. A malha atual NÃO foi alterada. A publicação versionada depende da vigência e da revisão das pendências.';
            const s=d.resumo;resumo.textContent=`${s.rotas_planilha} rotas · ${s.paradas} paradas · ${s.novas} novas · ${s.existentes} existentes · ${s.ausentes_ativas} ausentes ativas · ${s.terceirizadas} terceirizadas · ${s.com_impedimentos} com revisão obrigatória · ${s.com_calculo} com cálculo simulado.`;
            const render=()=>{body.replaceChildren();const q=norm(busca.value);for(const r of d.itens){if(q&&!norm(r.id+' '+r.categorias.join(' ')+' '+r.pendencias.join(' ')).includes(q))continue;if(filtro.value==='pendencias'&&!r.pendencias.length)continue;if(filtro.value==='ausentes'&&r.tipo!=='ausente')continue;const tr=document.createElement('tr');const campos=[r.id,r.tipo,r.categorias.join(' / '),r.dia_atual||'—', [r.dia_primeira,r.dia_ultima].filter(Boolean).join(' → ')||'—',r.minutos_atual??'—',r.minutos_propostos??'—',`${r.escalas_futuras} futura(s) / ${r.historico} histórica(s)`,r.pendencias.join('; ')||'Sem impedimento técnico nesta simulação'];for(const c of campos){const td=document.createElement('td');td.textContent=String(c);tr.append(td);}body.append(tr);}};
            busca.oninput=render;filtro.onchange=render;render();baixar.disabled=false;baixar.onclick=()=>{const url=URL.createObjectURL(new Blob([JSON.stringify(d,null,2)],{type:'application/json'}));const a=document.createElement('a');a.href=url;a.download='MBEscala_CDFT_Diagnostico_Malha_V985.json';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);};
        }catch(e){if(dlg.dataset.malhaRun!==run)return;status.textContent=`Diagnóstico não concluído: ${e.message}. Nenhuma publicação solicitada.`;throw e;}
    }
    return {detectar,parse,dataISO,horaISO,mostrar};
});
