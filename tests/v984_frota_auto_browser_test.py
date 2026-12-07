"""Actual modal + JS in Chromium with synthetic API, no corporate DB."""
from pathlib import Path
from playwright.sync_api import sync_playwright, expect

root = Path(__file__).resolve().parents[1]
html = (root / 'index.php').read_text()
a = html.index('<dialog id="frota-semanal-painel"')
modal = html[a:html.index('</dialog>', a)+9]
base = dict(status='sucesso', sigla_cd='CDFT', inicio='2026-12-13', fim='2026-12-19')

def estado(sem=4, aloc=0, trava=False):
    return dict(base, dias=[dict(data='2026-12-13', total=sem+aloc, sem_veiculo=sem)], sem_veiculo=sem, alocadas=aloc, planejamento_ativo=trava)

def p(i):
    return dict(id_escala=i, id_rota=f'TEST-{i}', data_escala='2026-12-13', id_veiculo=50+i, placa=f'TEST{i:03}', inicio_ocupacao='2026-12-13 08:00:00', fim_ocupacao='2026-12-13 10:00:00')

def pend(i):
    return dict(id_escala=i, id_rota=f'TEST-{i}', data_escala='2026-12-13', categoria='SEM_DADOS', motivo='Repouso não comprovado')

def cursor(i): return dict(data='2026-12-13', ordem_hora=28800, id_escala=i)

def previa(ps, pp, limite=5, apos=None, prox=None, sem=4):
    n=len(ps)+len(pp)
    return dict(base, propostas=ps, pendencias=pp, token='a'*64, compatibilidade_fisica='UNKNOWN', segmento=dict(limite=limite, analisadas=n, apos=apos, proximo=prox, sem_veiculo=sem, anteriores=0, posteriores=int(bool(prox))), resumo=dict(processadas=n, propostas=len(ps), pendentes=len(pp), inviaveis=0, indisponiveis=0, sem_dados=len(pp), aguardando_recurso=0, alocadas_na_semana=0))

def recibo(ps): return dict(status='sucesso', alocadas=len(ps), idempotente=False, alocacoes=ps, compatibilidade_fisica='UNKNOWN')

def r(acao,dados=None,erro=None,delay=None): return dict(acao='semanal_'+acao,dados=dados,erro=erro,delay=delay)

with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path='/usr/bin/chromium',args=['--no-sandbox'])
    page=browser.new_page(viewport={'width':1000,'height':800})
    errors=[]
    page.on('pageerror', lambda e: errors.append(str(e)))
    def abrir(*rs):
        page.set_content('<button id="frota-semanal-prever">Auto Preencher Frota</button>'+modal)
        page.add_script_tag(content='''
        window.calls=[]; window.respostas=[]; window.refreshes=0;
        window.APP_SESSION={sigla_cd:'CDFT',perfil_acesso:'admin'};
        window.app={session:window.APP_SESSION,API_URL:'/api',_formatDateBr:d=>d.split('-').reverse().join('/'),mensagemOperacional:s=>s,
        carregarFrota:()=>{window.refreshes++;},_fetchJson:async(url,options)=>{
          const acao=url.split('/').pop().split('?')[0]; const corpo=options.body?JSON.parse(options.body):null;
          window.calls.push({acao,corpo}); const r=window.respostas.shift();
          if(!r||r.acao!==acao)throw new Error('Resposta inesperada: '+acao);
          if(r.delay)await new Promise(resolve=>setTimeout(resolve,r.delay));
          if(r.erro){const e=new Error('erro simulado');e.httpStatus=r.erro;throw e;}return r.dados;
        }};''')
        page.add_script_tag(path=str(root/'js/frota-semanal.js'))
        page.evaluate("window.frotaSemanal.atualizarPeriodo('2026-12-13','2026-12-19','CDFT')")
        fila(*rs)
    def fila(*rs): page.evaluate('(rs)=>window.respostas.push(...rs)',list(rs))
    def el(s): return page.locator('#frota-semanal-'+s)
    def calls(): return page.evaluate('window.calls')
    def iniciar(): el('prever').click()
    def concluido(): expect(el('status')).to_contain_text('Processamento concluído'); expect(el('fechar')).to_be_enabled()
    abrir(r('estado',estado(),delay=300),r('previa',previa([p(1)],[pend(2)],prox=cursor(2))),r('confirmar',recibo([p(1)]),delay=300),r('previa',previa([], [pend(3)],apos=cursor(2),prox=cursor(3))),r('previa',previa([p(4)],[],apos=cursor(3))),r('confirmar',recibo([p(4)])),r('estado',estado(2,2)))
    iniciar(); expect(el('painel')).to_be_visible(); expect(el('fechar')).to_be_disabled(); concluido()
    assert el('confirmar').count()==0 and el('motivo').count()==0
    assert [x['acao'] for x in calls()]==['semanal_estado','semanal_previa','semanal_confirmar','semanal_previa','semanal_previa','semanal_confirmar','semanal_estado']
    assert calls()[2]['corpo']['motivo'].startswith('Auto Preencher Frota') and calls()[2]['corpo']['token']=='a'*64
    expect(el('total')).to_contain_text('4/4 viagens analisadas'); expect(el('total')).to_contain_text('2 confirmadas'); expect(el('acumuladas').locator('li')).to_have_count(2)
    el('fechar').click(); assert page.evaluate('window.refreshes')==1
    print('PASS um clique, confirmação automática, lote sem propostas, ordem e relatório final')
    abrir(r('estado',estado(1)),r('previa',erro=504),r('estado',estado(1)),r('previa',previa([p(1)],[],limite=3,sem=1)),r('confirmar',recibo([p(1)])),r('estado',estado(0,1)))
    iniciar(); concluido(); assert [x['corpo']['limite'] for x in calls() if x['acao']=='semanal_previa']==[5,3]
    print('PASS 504 na leitura, redução automática após verificar trava')
    abrir(r('estado',estado(1)),r('previa',erro=504),r('estado',estado(1,trava=True)))
    iniciar(); expect(el('status')).to_contain_text('Processamento interrompido'); expect(el('refazer')).to_be_visible(); assert len(calls())==3
    print('PASS trava ocupada impede repetição da prévia')
    abrir(r('estado',estado(2)),r('previa',previa([p(1)],[],prox=cursor(1),sem=2)),r('confirmar',erro=504))
    iniciar(); expect(el('status')).to_contain_text('Gravação deste lote não comprovada'); expect(el('total')).to_contain_text('1 com gravação a conferir'); expect(el('refazer')).to_be_visible(); assert len(calls())==3
    fila(r('estado',estado(1,1)),r('previa',previa([p(2)],[],sem=1)),r('confirmar',recibo([p(2)])),r('estado',estado(0,2)))
    el('refazer').click(); concluido(); assert [x['acao'] for x in calls()][3:]==['semanal_estado','semanal_previa','semanal_confirmar','semanal_estado']; expect(el('total')).to_contain_text('1 já alocadas no início')
    print('PASS timeout de escrita sem reenvio automático, retomada baseada no banco')
    abrir(r('estado',estado(1)),r('previa',previa([p(1)],[],sem=1)),r('confirmar',recibo([p(99)])))
    iniciar(); expect(el('status')).to_contain_text('Gravação deste lote não comprovada'); assert len(calls())==3
    print('PASS recibo divergente impede avanço')
    abrir(r('estado',estado(1)),r('previa',previa([p(1)],[],sem=1)),r('confirmar',recibo([p(1)])),r('estado',estado(1,0)))
    iniciar(); expect(el('status')).to_contain_text('divergência na contagem'); expect(el('refazer')).to_be_visible()
    print('PASS divergência final não reporta conclusão normal')
    abrir(r('estado',estado(0,4)),r('previa',previa([],[],sem=0)),r('estado',estado(0,4)))
    iniciar(); concluido(); assert not any(x['acao']=='semanal_confirmar' for x in calls())
    print('PASS semana já preenchida não grava')
    abrir(r('estado',estado(1)),r('previa',previa([p(1)],[],sem=1),delay=300))
    iniciar(); page.wait_for_function('window.calls.length===2'); page.evaluate("window.APP_SESSION.sigla_cd='CDNE'"); expect(el('fechar')).to_be_enabled(); assert len(calls())==2
    print('PASS alteração de CD bloqueia envio de escrita')
    # Full operational size, five per request, with both pending and successful outcomes.
    rs=[r('estado',estado(494))]; apos=None; total_gravadas=0
    for inicio in range(1,495,5):
        ids=list(range(inicio,min(inicio+5,495)))
        ps=[p(i) for i in ids if i%4]; pp=[pend(i) for i in ids if not i%4]
        prox=cursor(ids[-1]) if ids[-1]<494 else None
        rs.append(r('previa',previa(ps,pp,apos=apos,prox=prox,sem=494-total_gravadas)))
        if ps: rs.append(r('confirmar',recibo(ps))); total_gravadas+=len(ps)
        apos=prox
    rs.append(r('estado',estado(494-total_gravadas,total_gravadas)))
    abrir(*rs); iniciar(); concluido(); expect(el('total')).to_contain_text('494/494 viagens analisadas')
    assert len([x for x in calls() if x['acao']=='semanal_previa'])==99
    expect(el('acumuladas').locator('li')).to_have_count(494-total_gravadas)
    print('PASS semana sintética de 494 viagens e 99 lotes sem confirmação manual')
    assert not errors, errors
    browser.close()
