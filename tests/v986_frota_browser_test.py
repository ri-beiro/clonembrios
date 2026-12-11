"""Real modal + JS, synthetic API. No live DB or production access."""
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
root=Path(__file__).resolve().parents[1]
html=(root/'index.php').read_text(); a=html.index('<dialog id="frota-semanal-painel"'); modal=html[a:html.index('</dialog>',a)+9]
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path='/usr/bin/chromium',args=['--no-sandbox'])
    page=browser.new_page(); errors=[]; page.on('pageerror',lambda e:errors.append(str(e)))
    def abrir(n=494,mode='normal',prior=0):
        page.set_content('<button id="frota-semanal-prever">Auto Preencher Frota</button>'+modal)
        page.add_script_tag(content='''window.APP_SESSION={sigla_cd:'CDFT',perfil_acesso:'admin'};
        window.calls=[]; window.app={session:window.APP_SESSION,API_URL:'/api',_formatDateBr:s=>s,mensagemOperacional:s=>s,carregarFrota:()=>{},_fetchJson:async (url,o)=>{
        const acao=url.split('/').pop().split('?')[0], b=o.body?JSON.parse(o.body):null;window.calls.push({acao,b});
        const base={status:'sucesso',sigla_cd:'CDFT',inicio:'2026-12-13',fim:'2026-12-19'};
        if(acao==='semanal_estado'){return {...base,dias:[{data:'2026-12-13',total:window.n+window.prior,sem_veiculo:window.n-window.gravadas}],sem_veiculo:window.n-window.gravadas,alocadas:window.prior+window.gravadas,planejamento_ativo:window.mode==='trava'};}
        if(acao!=='semanal_automatico') throw Error('Ação inesperada');
        if(window.mode==='timeout'){const e=Error('504');e.httpStatus=504;throw e;}
        const ps=[], pp=[], start=b.apos?.id_escala||0,end=Math.min(window.n,start+b.limite);
        for(let i=start+1;i<=end;i++){const x={id_escala:i,id_rota:'R'+i,data_escala:'2026-12-13'};if(i%3===0)pp.push({...x,categoria:'SEM_DADOS',motivo:'Horário inválido'});else ps.push({...x,id_veiculo:i+100,placa:'TEST'+i,inicio_ocupacao:'2026-12-13 08:00:00',fim_ocupacao:'2026-12-13 12:00:00'});}
        const seg={limite:b.limite,analisadas:end-start,apos:b.apos,proximo:end<window.n?{data:'2026-12-13',ordem_hora:28800,id_escala:end}:null,sem_veiculo:window.n-window.gravadas,anteriores:0,posteriores:window.n-end};window.gravadas+=ps.length;
        if(window.mode==='cd')window.APP_SESSION.sigla_cd='CDJD';
        return {...base,pedido:window.mode==='pedido'?'errado':b.pedido,metricas:{analise_ms:10,gravacao_ms:10},token:'a'.repeat(64),compatibilidade_fisica:'UNKNOWN',propostas:ps,pendencias:pp,segmento:seg,resumo:{processadas:end-start,propostas:ps.length,pendentes:pp.length,inviaveis:0,indisponiveis:0,sem_dados:pp.length,aguardando_recurso:0,alocadas_na_semana:window.gravadas-ps.length},recibo:{status:'sucesso',idempotente:false,alocadas:ps.length,alocacoes:window.mode==='recibo'?[]:ps,compatibilidade_fisica:'UNKNOWN'}};
        }};''')
        page.evaluate('([n,mode,prior])=>{window.n=n;window.mode=mode;window.prior=prior;window.gravadas=0}',[n,mode,prior]);page.add_script_tag(path=str(root/'js/frota-semanal.js'));page.evaluate("window.frotaSemanal.atualizarPeriodo('2026-12-13','2026-12-19','CDFT')")
    def el(x):return page.locator('#frota-semanal-'+x)
    def calls():return page.evaluate('window.calls')
    def start():el('prever').click()
    def ok():expect(el('status')).to_contain_text('Processamento concluído');expect(el('fechar')).to_be_enabled()
    abrir();start();ok();expect(el('total')).to_contain_text('494/494');expect(el('total')).to_contain_text('330 veículos atribuídos');expect(el('resumo')).to_contain_text('Tempo total');
    post=[x for x in calls() if x['acao']=='semanal_automatico'];assert len(post)<40 and post[0]['b']['limite']==5 and max(x['b']['limite'] for x in post)==20 and len({x['b']['pedido'] for x in post})==len(post)
    print(f'PASS 494 viagens em {len(post)} requisições de lote, adaptação 5–20 e conferência final')
    abrir(4,'timeout');start();expect(el('status')).to_contain_text('Gravação deste lote não comprovada');assert len(calls())==2
    page.evaluate("window.mode='normal'");el('refazer').click();ok();assert calls()[3]['b']['limite']==2
    print('PASS 504 sem reenvio automático; retomada com lote menor')
    for mode in ['pedido','recibo']:
        abrir(4,mode);start();expect(el('status')).to_contain_text('Gravação deste lote não comprovada');assert len(calls())==2;print('PASS rejeita '+mode+' divergente')
    abrir(4,'trava');start();expect(el('status')).to_contain_text('Processamento interrompido');assert len(calls())==1;print('PASS trava ocupada impede escrita')
    abrir(0,'normal',20);start();ok();expect(el('total')).to_contain_text('20 já alocadas no início');print('PASS semana já preenchida')
    abrir(4,'cd');start();expect(el('status')).to_contain_text('CD ou perfil alterado');assert len(calls())==2;print('PASS troca de CD interrompe encadeamento')
    assert not errors,errors
    browser.close()
