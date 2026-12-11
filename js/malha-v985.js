/* V98.20: um clique para registrar, publicar e reescalar; recuperação explícita. */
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
    // A mesma leitura estrita em worker e no fallback, sem alterar o parser.
    function lerArquivo(bytes, nomeArquivo, cd, xlsx, fase) {
        fase(2);
        let wb;
        try { wb=xlsx.read(new Uint8Array(bytes),{type:'array',cellDates:false}); }
        catch(e) { throw new Error(/\.xlsb$/i.test(nomeArquivo)?'A biblioteca instalada não lê este XLSB. Use a cópia XLSX de valores (sem recalcular ou mudar AG).':'Não foi possível ler o XLSX.'); }
        const name=wb.SheetNames.find(n=>n.trim().toLowerCase()==='cadastro de rotas');
        if(!name||!wb.Sheets[name])throw new Error('Aba Cadastro de rotas não encontrada.');
        const sheet=wb.Sheets[name], limite=xlsx.utils.decode_range(sheet['!ref']||'A1:A1');
        if(limite.e.r>20000||limite.e.c>200)throw new Error('A aba ultrapassa os limites do diagnóstico (20.001 linhas e 201 colunas).');
        fase(3);
        const rows=xlsx.utils.sheet_to_json(sheet,{header:1,raw:true,defval:null,blankrows:true,range:0});
        return parse(rows,cd,!!wb.Workbook?.WBProps?.date1904);
    }
    const etapas=['Leitura do arquivo','Decodificação do Excel','Validação do layout e normalização da AG','Diagnóstico no servidor: cadastro, offload, cache, frota e escalas','Montagem do relatório'];
    const execucoes=new WeakMap();
    const pausaVisual=()=>new Promise(resolve=>setTimeout(resolve,50));
    function abrirProcessamento(nome='') {
        const dlg=document.getElementById('modal-malha-v985');
        if(!dlg)throw new Error('Atualize os arquivos da V98.10 e recarregue a página.');
        if(execucoes.get(dlg)?.ocupado)throw new Error('Já existe processamento da malha em andamento.');
        const run={dlg,ocupado:true,inicio:performance.now(),fase:0,desde:performance.now()};
        execucoes.set(dlg,run);
        const q=s=>dlg.querySelector(s);
        q('[data-malha-resultados]').hidden=true;q('[data-malha-processamento]').hidden=false;
        q('[data-malha-download]').disabled=true;q('[data-malha-download]').onclick=null;
        q('[data-malha-status]').textContent='Preparando diagnóstico somente leitura. Nenhuma alteração solicitada.';
        q('[data-malha-arquivo]').textContent=nome?`Arquivo: ${nome}`:'Cadastro de Rotas CDFT';
        q('[data-malha-historico]').replaceChildren();q('[data-malha-progresso]').value=0;
        dlg.querySelectorAll('details[open]').forEach(el=>el.open=false);
        dlg.removeAttribute('data-malha-concluido');
        q('[data-malha-fechar]').disabled=true;
        dlg.oncancel=e=>{if(execucoes.get(dlg)?.ocupado)e.preventDefault();};
        if(!dlg.open)dlg.showModal();
        const atualizar=()=>{q('[data-malha-tempo]').textContent=`Tempo decorrido: ${((performance.now()-run.inicio)/1000).toFixed(1)} s`;};
        atualizar();run.timer=setInterval(atualizar,250);run.atualizar=atualizar;
        return run;
    }
    function historico(run, texto) {
        const li=document.createElement('li');li.textContent=texto;run.dlg.querySelector('[data-malha-historico]').append(li);
    }
    function fase(run,n,detalhe='') {
        if(run.fase&&n>run.fase)historico(run,`${etapas[run.fase-1]} — concluída em ${((performance.now()-run.desde)/1000).toFixed(1)} s`);
        run.fase=n;run.desde=performance.now();
        const p=run.dlg.querySelector('[data-malha-progresso]');
        if(n===4)p.removeAttribute('value');else p.value=n-1;
        run.dlg.querySelector('[data-malha-etapa]').textContent=`Etapa ${n}/5 · ${etapas[n-1]}${detalhe?' · '+detalhe:''}`;
    }
    function finalizar(run,erro) {
        if(!run.ocupado)return;
        const q=s=>run.dlg.querySelector(s);
        clearInterval(run.timer);run.atualizar();run.ocupado=false;q('[data-malha-fechar]').disabled=false;
        const p=q('[data-malha-progresso]');
        if(erro){p.value=Math.max(0,run.fase-1);historico(run,`Interrompido: ${erro.message}`);q('[data-malha-etapa]').textContent='Diagnóstico interrompido';q('[data-malha-status]').textContent=`Diagnóstico não concluído: ${erro.message}. Nenhuma publicação solicitada.`;}
        else{run.dlg.setAttribute('data-malha-concluido','');historico(run,`${etapas[run.fase-1]} — concluída em ${((performance.now()-run.desde)/1000).toFixed(1)} s`);p.value=5;q('[data-malha-etapa]').textContent='5/5 etapas concluídas · diagnóstico somente leitura';}
    }
    async function carregar(app,file) {
        const run=abrirProcessamento(file.name);
        try {
            fase(run,1);await pausaVisual();
            let worker=null;
            if(typeof Worker!=='function')throw new Error('Leitor em segundo plano indisponível neste navegador. Use Chrome ou Edge atualizado.');
            try{worker=new Worker('js/malha-v988-worker.js?v=98.10');}catch(e){throw new Error('Não foi possível iniciar o leitor em segundo plano. Confira a publicação e permissões do worker.');}
            let parsed;
            if(worker){
                try{parsed=await new Promise((resolve,reject)=>{
                    worker.onmessage=e=>{const m=e.data;if(m.tipo==='fase')fase(run,m.fase);else if(m.tipo==='resultado')resolve(m.parsed);else if(m.tipo==='erro')reject(new Error(m.msg));};
                    worker.onerror=()=>reject(new Error('Não foi possível executar o leitor do Excel. Confira a publicação do worker e recarregue a página.'));
                    worker.onmessageerror=()=>reject(new Error('Resposta inválida do leitor do Excel.'));
                    worker.postMessage({file,cd:app.session.sigla_cd});
                });}finally{worker.terminate();}
            }
            return await mostrar(app,parsed,run);
        }catch(e){finalizar(run,e);throw e;}
    }
    async function respostaJSON(res) {
        const ref=res.headers?.get?.('X-MBEscala-Request-ID')||'';
        const tipo=(res.headers?.get?.('Content-Type')||'').split(';')[0].slice(0,80);
        let d;
        try{d=await res.json();}catch(e){throw new Error(`Resposta do servidor não é JSON válido (HTTP ${res.status}${tipo?', '+tipo:''}${ref?', referência '+ref:''})`);}
        if(!d||typeof d!=='object')throw new Error(`Resposta JSON sem objeto de operação (HTTP ${res.status})`);
        if([502,503,504].includes(res.status))throw new Error((d.msg||`HTTP ${res.status}: servidor indisponível ou tempo limite excedido`)+(ref?` · referência ${ref}`:''));
        return d;
    }
    async function mostrar(app, parsed, run=abrirProcessamento()) {
        const dlg=run.dlg;
        try{
        // Consulta de revisão registrada não depende de uma nova planilha.
        if(parsed){
            if(!run.fase){run.fase=3;historico(run,'Arquivo já lido e normalizado pelo importador.');}
            fase(run,4,`${parsed.rotas.length} rotas · ${parsed.paradas??parsed.rotas.reduce((n,r)=>n+r.paradas.length,0)} paradas · aguardando resposta integral`);
        }
        const status=dlg.querySelector('[data-malha-status]'), resumo=dlg.querySelector('[data-malha-resumo]'), body=dlg.querySelector('tbody'), baixar=dlg.querySelector('[data-malha-download]'), busca=dlg.querySelector('[data-malha-busca]'), filtro=dlg.querySelector('[data-malha-filtro]');
        status.textContent='Conferindo programação, offload, cache e escalas vinculadas. Nenhuma escrita.';resumo.textContent='';body.replaceChildren();baixar.disabled=true;baixar.onclick=null;busca.value='';filtro.value='todas';busca.oninput=null;filtro.onchange=null;
        const abaRelatorio=dlg.querySelector('[data-malha-aba-relatorio]'), abaRevisao=dlg.querySelector('[data-malha-aba-revisao]'), painelRelatorio=dlg.querySelector('[data-malha-painel-relatorio]'), painelRevisao=dlg.querySelector('[data-malha-revisao]');
        const selecionarAba=revisao=>{painelRelatorio.hidden=revisao;painelRevisao.hidden=!revisao;abaRelatorio.setAttribute('aria-pressed',String(!revisao));abaRevisao.setAttribute('aria-pressed',String(revisao));};
        abaRelatorio.onclick=()=>selecionarAba(false);abaRevisao.onclick=()=>selecionarAba(true);selecionarAba(false);
        const formulario=dlg.querySelector('[data-malha-formulario]');
        formulario.hidden=!parsed;
        const registrar=dlg.querySelector('[data-malha-registrar]'), listar=dlg.querySelector('[data-malha-listar]'), revStatus=dlg.querySelector('[data-malha-revisao-status]'), revLista=dlg.querySelector('[data-malha-revisoes-lista]'), vigencia=dlg.querySelector('[data-malha-vigencia]'), motivo=dlg.querySelector('[data-malha-motivo]'), novas=dlg.querySelector('[data-malha-novas]');
        // Limpa os dados da revisão anterior antes de exibir um novo diagnóstico.
        if(registrar){registrar.disabled=true;registrar.onclick=null;revStatus.textContent='';revLista.replaceChildren();novas.replaceChildren();vigencia.value='';motivo.value='';}
        const requisitar=async(acao,body,timeout=120000)=>{
            const ctrl=new AbortController();const t=setTimeout(()=>ctrl.abort(),timeout);
            const opt=body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body),signal:ctrl.signal}:{method:'GET',signal:ctrl.signal};
            try{const response=await fetch(`${app.API_URL}/rotas/${acao}`,opt);const r=await respostaJSON(response);if(!response.ok||r.status!=='sucesso')throw new Error((r.msg||`HTTP ${response.status}`)+(r.referencia?` · referência ${r.referencia}`:''));return r;}
            catch(e){if(e.name==='AbortError')throw new Error('Tempo limite no navegador; o servidor pode ainda estar processando. Consulte o estado antes de repetir');throw e;}
            finally{clearTimeout(t);}
        };
        const executar=async fn=>{
            if(run.ocupado)return;run.ocupado=true;
            const close=dlg.querySelector('[data-malha-fechar]'), painel=dlg.querySelector('[data-malha-revisao-processando]'), tempo=dlg.querySelector('[data-malha-revisao-tempo]');
            close.disabled=true;abaRelatorio.disabled=true;abaRevisao.disabled=true;if(registrar)registrar.disabled=true;if(listar)listar.disabled=true;
            const inicio=performance.now(), tick=()=>{tempo.textContent=`Operação de revisão em andamento · ${((performance.now()-inicio)/1000).toFixed(1)} s`;};
            painel.hidden=false;painel.querySelector('progress').removeAttribute('value');tick();const timer=setInterval(tick,250);
            try{await fn();}catch(e){revStatus.textContent='Não foi possível confirmar a operação: '+e.message+'. Consulte revisões antes de repetir.';}
            finally{clearInterval(timer);painel.hidden=true;run.ocupado=false;close.disabled=false;abaRelatorio.disabled=false;abaRevisao.disabled=false;if(listar)listar.disabled=false;if(registrar&&registrar.onclick)registrar.disabled=false;}
        };
        const botao=(texto,fn,classe='btn btn-secondary')=>{const b=document.createElement('button');b.type='button';b.className=classe;b.textContent=texto;b.onclick=fn;return b;};
        const operacao=(id,etapa,extra={})=>requisitar('malha_v987_ativar',{id,etapa,confirmar:true,...extra},etapa==='estado'?15000:120000);
        const barra=dlg.querySelector('[data-malha-revisao-processando] progress');
        const progressoPreparacao=(p)=>{barra.max=Math.max(1,p.total_registros);barra.value=p.registros;revStatus.textContent=`Preparação sem alterar a operação · ${p.registros}/${p.total_registros} registros conferidos · ${p.lotes}/${p.total} lotes gravados${p.ultimo_tipo?' · '+p.ultimo_tipo:''}.`;};
        const consultarDurante=async(id,fn)=>{
            let ativo=true,consultando=false;
            const consultar=async()=>{if(!ativo||consultando)return;consultando=true;try{const s=await operacao(id,'estado');if(ativo)revStatus.textContent=s.ativada?'Publicação confirmada no banco. Conferindo resposta da operação…':s.trava_ocupada?'Publicação: trava do CD ocupada; ainda sem COMMIT comprovado.':'Publicação: trava livre; ainda sem COMMIT comprovado.';}catch(e){if(ativo)revStatus.textContent='Publicação em execução; consulta de estado temporariamente indisponível.';}finally{consultando=false;}};
            const t=setInterval(consultar,5000);try{return await fn();}finally{ativo=false;clearInterval(t);}
        };
        const resumoOperacional=(r,estadoIncerto=false)=>{
            revLista.replaceChildren();const p=r.progresso||{},rel=r.relatorio||{},s=rel.resumo||r.resumo||{};
            if(r.preparacao&&!r.ativada){const p=r.preparacao;const el=document.createElement('p');el.textContent=`Preparação persistida: ${p.registros}/${p.total_registros} registros · ${p.lotes}/${p.total} lotes. ${estadoIncerto?'Estado da publicação ainda não confirmado.':'Nenhum dado operacional alterado.'}`;revLista.append(el);}
            if(r.ativada){const prog=document.createElement('progress');prog.max=Math.max(1,(p.total||0)*3);prog.value=(p.fase1||0)+(p.fase2||0)+(p.fase3||0);prog.style.width='100%';revLista.append(prog);
                const msg=document.createElement('p');msg.textContent=`${p.fase3||0}/${p.total||0} viagens concluídas · ${p.motoristas||0} com motorista · ${p.veiculos||0} com veículo · ${p.canceladas||0} canceladas · ${p.sem_motorista||0} sem motorista · ${p.sem_veiculo||0} sem veículo`;revLista.append(msg);}
            const ul=document.createElement('ul');for(const [k,v] of Object.entries(s)){const li=document.createElement('li');li.textContent=k.replaceAll('_',' ')+': '+v;ul.append(li);}revLista.append(ul);
            const problemas=r.bloqueios_globais||[];for(const m of problemas){const el=document.createElement('p');el.textContent=m;revLista.append(el);}
            for(const [titulo,obj] of [['Rotas pendentes (não alocar; revisar cadastro)',r.pendentes||rel.pendentes||{}],['Avisos de recorrência e frota',r.avisos||rel.avisos||{}]]){
                if(!Object.keys(obj).length)continue;const d=document.createElement('details'),sum=document.createElement('summary'),u=document.createElement('ul');sum.textContent=`${titulo}: ${Object.keys(obj).length}`;d.append(sum);for(const [id,m] of Object.entries(obj)){const li=document.createElement('li');li.textContent=id+': '+m.join('; ');u.append(li);}d.append(u);revLista.append(d);
            }
        };
        const rodarLotes=async(id,estado)=>{
            let r=estado||await operacao(id,'estado'),limite=3,lotes=0,ultimoMs=0;
            if(!r.ativada){revStatus.textContent='Revisão ainda não publicada.';return;}
            status.textContent='Malha publicada no banco. Confira o estado do replanejamento.';
            if(r.legado){revStatus.textContent='Revisão ativada pelo fluxo anterior; não há fila operacional.';return;}
            resumoOperacional(r);
            // Atualizar somente os indicadores, não reconstruir a lista de pendências em cada lote.
            const prog=revLista.querySelector('progress'),msg=prog?.nextElementSibling;
            const atualizar=p=>{if(prog){prog.max=Math.max(1,p.total*3);prog.value=p.fase1+p.fase2+p.fase3;}if(msg)msg.textContent=`${p.fase3}/${p.total} viagens concluídas · ${p.motoristas||0} com motorista · ${p.veiculos||0} com veículo · ${p.canceladas||0} canceladas · ${p.sem_motorista||0} sem motorista · ${p.sem_veiculo||0} sem veículo`;};
            while(!r.concluido){
                const p=r.progresso;
                const fase=Number.isInteger(p.proxima_etapa)?p.proxima_etapa:(p.fase1<p.total?0:p.fase2<p.total?1:2);
                const etapa=['Preservando vínculos','Recuperando motoristas','Recuperando veículos','Preparando novas viagens','Alocando motoristas das novas viagens','Alocando veículos das novas viagens'][fase]||'Replanejando';
                const teto=fase%3===1?8:20;limite=Math.min(teto,limite);
                revStatus.textContent=`${etapa} · ${p.fase3}/${p.total} concluídas · vínculos ${p.fase1}/${p.total} · motoristas ${p.fase2}/${p.total} · ${lotes} lotes nesta execução${lotes?' · último '+(ultimoMs/1000).toFixed(1)+' s':''}. Próximo lote: até ${limite}.`;
                atualizar(p);barra.max=Math.max(1,p.total*3);barra.value=p.fase1+p.fase2+p.fase3;await pausaVisual();const inicio=performance.now();
                let novo;
                try{novo=await operacao(id,'lote',{limite});if(!novo.ativada||!novo.progresso)throw new Error('Estado da publicação não comprovado.');}
                catch(e){
                    // Um erro de transporte pode ocorrer depois do COMMIT. Consultar, nunca reenviar a escrita.
                    try{const s=await operacao(id,'estado');resumoOperacional(s);if(s.ativada)status.textContent='Malha publicada no banco. Confira o estado do replanejamento.';}
                    catch(consulta){resumoOperacional(r,true);}
                    throw e;
                }
                const a=p.fase1+p.fase2+p.fase3,b=novo.progresso.fase1+novo.progresso.fase2+novo.progresso.fase3;
                if(b<=a&&!novo.concluido)throw new Error('Lote sem avanço. Consulte a revisão.');
                ultimoMs=performance.now()-inicio;lotes++;
                limite=ultimoMs<1800?Math.min(teto,limite+2):ultimoMs>5000?Math.max(1,Math.floor(limite/2)):limite;
                // Relatório inicial permanece em memória; o servidor não precisa reenviá-lo.
                r={...r,...novo};atualizar(r.progresso);
            }
            resumoOperacional(r);status.textContent='Nova malha publicada e replanejamento concluído.';revStatus.textContent=`Publicação e replanejamento concluídos. ${lotes} lotes nesta execução. Confira as pendências e atualize a malha e os Gantts.`;
        };
        const prepararEPublicar=async(id,r)=>{
            revLista.querySelectorAll('button').forEach(b=>b.disabled=true);
            let p=r.preparacao;const hash=r.hash;
            if(!p||!hash)throw new Error('Preparação não encontrada. Reanalise o impacto.');
            while(p.lotes<p.total){
                progressoPreparacao(p);await pausaVisual();
                const novo=await operacao(id,'preparar_lote',{hash});
                if(novo.ativada){await rodarLotes(id,novo);return;}
                const q=novo.preparacao;
                if(!q||q.lotes<=p.lotes||q.total!==p.total||q.registros<p.registros||q.total_registros!==p.total_registros)throw new Error('Preparação sem avanço confirmado. Consulte a revisão.');
                p=q;progressoPreparacao(p);
            }
            if(p.registros!==p.total_registros)throw new Error('Preparação incompleta.');
            barra.removeAttribute('value');status.textContent='Publicação solicitada. Aguardando comprovação da gravação.';revStatus.textContent='Preparação concluída. Revalidando fontes e efetuando troca atômica; não há percentual interno antes do COMMIT.';
            await pausaVisual();
            let pub;
            try { pub=await consultarDurante(id,()=>operacao(id,'publicar',{hash})); }
            catch(e){
                // Do not resend the write. p is the last acknowledged staging state.
                resumoOperacional({...r,preparacao:p},true);
                status.textContent='Publicação sem confirmação nesta resposta. Consulte o estado no banco.';
                revLista.append(botao('Consultar estado',()=>executar(()=>consultarEstado(id))));
                throw e;
            }
            if(!pub.ativada)throw new Error('Publicação não comprovada.');
            await rodarLotes(id,pub);
        };
        // Consultar nunca dispara escrita. Retomar é uma autorização explícita separada.
        const consultarEstado=async(id)=>{
            const r=await operacao(id,'estado');resumoOperacional(r);
            if(r.trava_ocupada){revStatus.textContent='Trava do CD ocupada. Nenhuma nova escrita solicitada.';revLista.append(botao('Consultar estado',()=>executar(()=>consultarEstado(id))));return;}
            if(r.ativada){status.textContent='Malha publicada no banco.';revStatus.textContent=r.concluido?'Publicação e replanejamento concluídos.':'Malha publicada; replanejamento pendente.';}
            else{status.textContent='Revisão ainda não publicada no banco.';revStatus.textContent='Revisão registrada, ainda não publicada. Nenhuma nova escrita solicitada.';}
            if(!r.concluido)revLista.append(botao('Publicar / retomar',()=>ativar(id),'btn btn-primary'));
        };
        // Revisão publicada cujo replanejamento ainda não terminou (somente leitura).
        const revisaoPendente=async(atual)=>{
            const lista=await requisitar('malha_v987_listar');
            for(const v of (lista.revisoes||[]).filter(v=>v.ativado_em&&Number(v.id)!==Number(atual)).sort((a,b)=>Number(a.id)-Number(b.id))){
                const e=await operacao(Number(v.id),'estado');
                if(e.trava_ocupada)throw new Error('Trava do CD ocupada. Aguarde a operação atual terminar');
                if(e.ativada&&!e.concluido&&!e.legado)return {...e,revisao:Number(v.id)};
                // Fila já concluída sem a data de conclusão gravada: um lote apenas registra a conclusão.
                if(e.ativada&&e.concluido&&!e.legado)await operacao(Number(v.id),'lote',{limite:1});
            }
            return null;
        };
        const continuar=async(id,tentativa=0)=>{
            try{
                revStatus.textContent='Consultando estado persistido da revisão…';const r=await operacao(id,'estado');
                if(r.trava_ocupada){revStatus.textContent='Trava do CD ocupada. Nenhuma nova escrita solicitada.';revLista.replaceChildren(botao('Consultar estado',()=>executar(()=>consultarEstado(id))));return;}
                if(r.ativada){await rodarLotes(id,r);return;}
                // Sempre recalcular janela e fontes antes de nova tentativa autorizada.
                revStatus.textContent='Revisão registrada. Calculando impacto atual…';const impacto=await operacao(id,'impacto');
                if(impacto.ativada){await rodarLotes(id,impacto);return;}
                resumoOperacional(impacto);
                // V98.17: se o único impedimento é o replanejamento pendente de uma publicação anterior,
                // concluir essa fila (mesmos lotes e travas) e então recalcular o impacto desta revisão.
                const PENDENTE='Conclua o replanejamento da publicação anterior.';
                const bloqueios=impacto.bloqueios_globais||[];
                if(bloqueios.length&&bloqueios.every(b=>b===PENDENTE)&&tentativa<3){
                    const anterior=await revisaoPendente(id);
                    if(!anterior){revStatus.textContent='Conclusão anterior registrada. Recalculando o impacto…';await continuar(id,tentativa+1);return;}
                    if(anterior){
                        revStatus.textContent=`Concluindo o replanejamento da revisão ${anterior.revisao} antes de publicar a revisão ${id}…`;
                        await rodarLotes(anterior.revisao,anterior);
                        revStatus.textContent=`Revisão ${anterior.revisao} concluída. Recalculando o impacto da revisão ${id} sobre a malha atualizada…`;
                        await continuar(id,tentativa+1);
                        return;
                    }
                }
                if(impacto.bloqueios_globais?.length||!impacto.preparacao){revStatus.textContent='Publicação bloqueada. Confira os impedimentos; nenhuma alteração operacional.';revLista.append(botao('Consultar estado',()=>executar(()=>consultarEstado(id))));return;}
                await prepararEPublicar(id,impacto);
            }catch(e){
                // Não repetir registro, publicação ou lote após resposta incerta.
                if(![...revLista.querySelectorAll('button')].some(b=>b.textContent==='Consultar estado'))revLista.append(botao('Consultar estado',()=>executar(()=>consultarEstado(id))));
                throw e;
            }
        };
        const ativar=id=>executar(()=>continuar(id));
        if(listar)listar.onclick=()=>executar(async()=>{const r=await requisitar('malha_v987_listar');revLista.replaceChildren();for(const v of r.revisoes){const row=document.createElement('div');const span=document.createElement('span');span.textContent=`Revisão ${v.id} · ${v.vigencia} · ${v.ativado_em?'Publicada':'Registrada'} · ${v.motivo} `;row.append(span);row.append(botao('Baixar backup',()=>executar(async()=>{const r=await requisitar('malha_v987_backup?id='+encodeURIComponent(v.id));const url=URL.createObjectURL(new Blob([JSON.stringify(r.backup,null,2)],{type:'application/json'}));const a=document.createElement('a');a.href=url;a.download='MBEscala_CDFT_revisao_'+v.id+'.json';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);})));row.append(botao(v.ativado_em?'Retomar replanejamento':'Publicar / retomar',()=>ativar(Number(v.id))));revLista.append(row);}revStatus.textContent=`${r.revisoes.length} revisão(ões) registradas.`;});
        if(!parsed){
            status.textContent='Consulta de revisões registradas. Nenhuma nova planilha necessária.';
            dlg.querySelector('[data-malha-arquivo]').textContent='Revisões da malha CDFT';
            dlg.querySelector('[data-malha-etapa]').textContent='Consulta de revisões';
            dlg.querySelector('[data-malha-resultados]').hidden=false;selecionarAba(true);abaRelatorio.hidden=true;
            dlg.querySelector('[data-malha-processamento]').hidden=true;
            clearInterval(run.timer);run.ocupado=false;dlg.querySelector('[data-malha-fechar]').disabled=false;listar.click();return;
        }
        abaRelatorio.hidden=false;dlg.querySelector('[data-malha-processamento]').hidden=false;
            const payload=JSON.stringify({diagnostico_malha_v985:true,validar_apenas:true,rotas:parsed.rotas});
            if(new TextEncoder().encode(payload).length>5*1024*1024)throw new Error('Planilha excede o limite de 5 MB de dados normalizados.');
            const res=await fetch(`${app.API_URL}/rotas/importar_excel`,{method:'POST',headers:{'Content-Type':'application/json'},body:payload});
            const d=await respostaJSON(res);if(!res.ok||d.status!=='sucesso'||d.somente_leitura!==true||!d.resumo||!Array.isArray(d.itens))throw new Error(d.msg||`HTTP ${res.status}: diagnóstico não comprovado`);
            fase(run,5);await pausaVisual();
            status.textContent='Diagnóstico concluído. A malha atual NÃO foi alterada. Confira a vigência e clique em Publicar e reescalar.';
            const s=d.resumo;resumo.textContent=`${s.rotas_planilha} rotas · ${s.paradas} paradas · ${s.novas} novas · ${s.existentes} existentes · ${s.ausentes_ativas} ausentes ativas · ${s.terceirizadas} terceirizadas · ${s.com_impedimentos} com revisão obrigatória · ${s.com_calculo} com cálculo simulado.`;
            let pagina=0;const porPagina=50, anterior=dlg.querySelector('[data-malha-anterior]'), proxima=dlg.querySelector('[data-malha-proxima]'), paginaLabel=dlg.querySelector('[data-malha-pagina]');
            const render=()=>{
                dlg.querySelector('[data-malha-tabela]').scrollTop=0;body.replaceChildren();const q=norm(busca.value);
                const itens=d.itens.filter(r=>(!q||norm(r.id+' '+r.categorias.join(' ')+' '+r.pendencias.join(' ')).includes(q))&&(filtro.value!=='pendencias'||r.pendencias.length)&&(filtro.value!=='ausentes'||r.tipo==='ausente'));
                const totalPaginas=Math.max(1,Math.ceil(itens.length/porPagina));pagina=Math.min(pagina,totalPaginas-1);
                for(const r of itens.slice(pagina*porPagina,(pagina+1)*porPagina)){
                    const tr=document.createElement('tr');const campos=[r.id,r.tipo,r.categorias.join(' / ')+(d.propostas_cadastro?.[r.id]?.tipo_veiculo?' · '+d.propostas_cadastro[r.id].tipo_veiculo:d.propostas_cadastro?.[r.id]?.categoria_status==='revisar'?' · Tipo a revisar':''),r.dia_atual||'—',[r.dia_primeira,r.dia_ultima].filter(Boolean).join(' → ')||'—',r.minutos_atual??'—',r.minutos_propostos??'—',`${r.escalas_futuras} futura(s) / ${r.historico} histórica(s)`];
                    for(const c of campos){const td=document.createElement('td');td.textContent=String(c);tr.append(td);}
                    const td=document.createElement('td');if(r.pendencias.length){const detalhes=document.createElement('details'),sum=document.createElement('summary'),ul=document.createElement('ul');sum.textContent=`${r.pendencias.length} pendência(s) · ${r.pendencias[0]}`;for(const m of r.pendencias){const li=document.createElement('li');li.textContent=m;ul.append(li);}detalhes.append(sum,ul);td.append(detalhes);}else td.textContent='Sem impedimento técnico nesta simulação';tr.append(td);body.append(tr);
                }
                paginaLabel.textContent=`${itens.length} rotas no filtro · página ${pagina+1}/${totalPaginas}`;anterior.disabled=pagina===0;proxima.disabled=pagina+1>=totalPaginas;
            };
            anterior.onclick=()=>{pagina--;render();};proxima.onclick=()=>{pagina++;render();};
            if(registrar&&d.token_revisao){
                vigencia.min=d.data_banco;vigencia.value=d.data_banco;motivo.value='Atualização da malha operacional CDFT';
                const dias=['Domingo','Segunda-feira','Terca-feira','Quarta-feira','Quinta-feira','Sexta-feira','Sabado'];const campos={};
                const select=vals=>{const el=document.createElement('select');el.className='input-modern';for(const v of ['',...vals]){const op=document.createElement('option');op.value=v;op.textContent=v||'A confirmar';el.append(op);}return el;};
                for(const i of d.itens.filter(x=>(x.tipo==='nova'||(x.cadastro_pendente&&!x.dia_atual))&&!x.categorias.includes('MOD-AVI-FT'))){const row=document.createElement('div');const label=document.createElement('span'),p=d.propostas_cadastro?.[i.id]||{};label.textContent=`${i.id} · ${i.grupo_atual||p.grupo||'Entrega C'} · ${p.tipo_veiculo||'Tipo a revisar'} `;const dia=select(dias);dia.value=dias.includes(p.dia_sugerido)?p.dia_sugerido:'';dia.setAttribute('aria-label','Dia '+i.id);row.append(label,dia);novas.append(row);campos[i.id]={dia,grupo:p.grupo||'Entrega C'};}
                registrar.disabled=false;registrar.onclick=()=>executar(async()=>{
                    if(!vigencia.value||motivo.value.trim().length<8){revStatus.textContent='Informe vigência e motivo da atualização.';return;}
                    const revisoes_rotas={};for(const [id,x] of Object.entries(campos)){if(x.dia.value)revisoes_rotas[id]={dia:x.dia.value,grupo:x.grupo};}
                    // Este único clique autoriza registrar, preparar, publicar e reescalar.
                    const dados={confirmar:true,malha_completa:true,aceitar_arredondamento:true,vigencia:vigencia.value,motivo:motivo.value.trim(),token:d.token_revisao,fonte:{diagnostico_malha_v985:true,validar_apenas:true,rotas:parsed.rotas,revisoes_rotas}};
                    registrar.onclick=null;registrar.disabled=true;
                    revStatus.textContent='Registrando fonte, diagnóstico e cadastro anterior…';
                    const r=await requisitar('malha_v987_registrar',dados);
                    if(!Number.isSafeInteger(Number(r.revisao))||Number(r.revisao)<1)throw new Error('Registro da revisão não comprovado. Consulte revisões');
                    formulario.hidden=true;
                    await continuar(Number(r.revisao));
                });
            }
            busca.oninput=filtro.onchange=()=>{pagina=0;render();};render();baixar.disabled=false;baixar.onclick=()=>{const url=URL.createObjectURL(new Blob([JSON.stringify(d,null,2)],{type:'application/json'}));const a=document.createElement('a');a.href=url;a.download='MBEscala_CDFT_Diagnostico_Malha_V985.json';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);};
            dlg.querySelector('[data-malha-resultados]').hidden=false;finalizar(run);if(d.token_revisao)selecionarAba(true);
        }catch(e){finalizar(run,e);throw e;}
    }
    async function revalidarUltima(app){
        const run=abrirProcessamento('Fonte registrada da última revisão publicada');
        try{fase(run,1);const res=await fetch(`${app.API_URL}/rotas/malha_v9820_fonte`);const d=await respostaJSON(res);if(!res.ok||d.status!=='sucesso'||!Array.isArray(d.rotas))throw new Error(d.msg||'Fonte registrada indisponível.');
            fase(run,3,`Revisão ${d.revisao}`);return await mostrar(app,{rotas:d.rotas},run);
        }catch(e){finalizar(run,e);throw e;}
    }
    function consultar(app){return mostrar(app,null,abrirProcessamento());}
    return {detectar,parse,dataISO,horaISO,lerArquivo,carregar,mostrar,consultar,revalidarUltima};
});
