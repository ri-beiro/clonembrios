"""Browser test of actual modal HTML and JS with controlled synthetic API responses; no database."""
from pathlib import Path
from playwright.sync_api import sync_playwright, expect

root = Path(__file__).resolve().parents[1]
html = (root / 'index.php').read_text()
if 'v=98.4-auto' in html:
    print('SKIP cenário de confirmação manual da V98.3; substituído pelo v984_frota_auto_browser_test.py')
    raise SystemExit(0)
modal = html[html.index('<dialog id="frota-semanal-painel"'):html.index('</dialog>', html.index('<dialog id="frota-semanal-painel"'))+9]
with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path='/usr/bin/chromium', args=['--no-sandbox'])
    page = browser.new_page(viewport={'width':1000,'height':800})
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.set_content('<button id="frota-semanal-prever">Gerar prévia semanal</button>'+modal)
    page.add_script_tag(content='''
    window.calls=[]; window.respostas=[]; window.refreshes=0;
    window.app={API_URL:'/api',_formatDateBr:d=>d.split('-').reverse().join('/'),mensagemOperacional:s=>s,
        carregarFrota:()=>{window.refreshes++;},
        _fetchJson:async (url,options)=>{
            const acao=url.split('/').pop().split('?')[0];
            const corpo=options.body?JSON.parse(options.body):null;
            window.calls.push({acao,corpo});
            const r=window.respostas.shift();
            if(!r || r.acao!==acao)throw new Error('Resposta inesperada: '+acao);
            if(r.delay)await new Promise(resolve=>setTimeout(resolve,r.delay));
            if(r.erro){const e=new Error('erro simulado');e.httpStatus=r.erro;throw e;}
            return r.dados;
        }
    };''')
    page.add_script_tag(path=str(root/'js/frota-semanal.js'))
    page.evaluate("window.frotaSemanal.atualizarPeriodo('2026-12-13','2026-12-19','CDFT')")
    base={'status':'sucesso','sigla_cd':'CDFT','inicio':'2026-12-13','fim':'2026-12-19'}
    estado={**base,'dias':[{'data':'2026-12-13','total':3,'sem_veiculo':3},{'data':'2026-12-14','total':1,'sem_veiculo':1}], 'sem_veiculo':4,'alocadas':0,'planejamento_ativo':False}
    def fila(*rs): page.evaluate('(rs)=>window.respostas.push(...rs)',list(rs))
    def resp(acao,dados=None,erro=None,delay=None): return dict(acao=acao,dados=dados,erro=erro,delay=delay)
    def el(s): return page.locator('#frota-semanal-'+s)
    p={'id_escala':1,'id_rota':'TEST-01','data_escala':'2026-12-13','placa':'TESTE01','inicio_ocupacao':'2026-12-13 08:00:00','fim_ocupacao':'2026-12-13 10:00:00'}
    pend={'id_escala':2,'id_rota':'TEST-02','data_escala':'2026-12-13','motivo':'Sem dados','categoria':'SEM_DADOS'}
    cursor={'data':'2026-12-13','ordem_hora':36000,'id_escala':3}
    def previa(propostas,pendencias,limite,apos=None,prox=None):
        n=len(propostas)+len(pendencias)
        return {**base,'propostas':propostas,'pendencias':pendencias,'token':'a'*64,'compatibilidade_fisica':'UNKNOWN',
                'segmento':{'limite':limite,'analisadas':n,'apos':apos,'proximo':prox,'sem_veiculo':4,'anteriores':0,'posteriores':int(bool(prox))},
                'resumo':{'processadas':n,'propostas':len(propostas),'pendentes':len(pendencias),'inviaveis':0,'indisponiveis':0,'sem_dados':len(pendencias),'aguardando_recurso':0,'alocadas_na_semana':0}}
    fila(resp('semanal_estado',estado,delay=250),resp('semanal_previa',erro=504,delay=500))
    el('prever').click(); expect(el('painel')).to_be_visible(); expect(el('fechar')).to_be_disabled()
    expect(el('status')).to_contain_text('Servidor não respondeu a tempo'); expect(el('refazer')).to_be_visible()
    assert page.evaluate('window.calls[1].corpo.limite')==5
    assert page.evaluate("window.calls.filter(c=>c.acao==='semanal_confirmar').length")==0
    print('PASS modal antes do cálculo, 504 não grava e reduz lote')
    fila(resp('semanal_estado',{**estado,'planejamento_ativo':True})); el('refazer').click()
    expect(el('status')).to_contain_text('Nenhuma nova prévia foi enviada')
    assert page.evaluate("window.calls.filter(c=>c.acao==='semanal_previa').length")==1
    print('PASS trava ocupada impede outra prévia')
    fila(resp('semanal_estado',estado),resp('semanal_previa',previa([p],[pend,{**pend,'id_escala':3}],3,prox=cursor)))
    el('refazer').click(); expect(el('total')).to_contain_text('3/4 viagens analisadas'); expect(el('confirmar')).to_be_disabled()
    assert page.evaluate('window.calls[4].corpo.limite')==3
    el('motivo').fill('Validação sintética'); fila(resp('semanal_confirmar',erro=504)); el('confirmar').click()
    expect(el('status')).to_contain_text('Confirmação não comprovada'); expect(el('motivo')).to_be_disabled(); expect(el('proximo')).to_be_disabled()
    print('PASS confirmação manual; timeout conserva token e impede avançar')
    fila(resp('semanal_estado',estado),resp('semanal_confirmar',{'alocadas':1,'idempotente':True}),resp('semanal_previa',previa([], [{**pend,'id_escala':4,'data_escala':'2026-12-14'}],3,apos=cursor)))
    el('confirmar').click(); expect(el('total')).to_contain_text('4/4 viagens analisadas'); expect(el('total')).to_contain_text('1 confirmadas')
    assert page.evaluate("window.calls.filter(c=>c.acao==='semanal_confirmar').length")==2
    assert page.evaluate("JSON.stringify(window.calls.filter(c=>c.acao==='semanal_confirmar')[0].corpo)===JSON.stringify(window.calls.filter(c=>c.acao==='semanal_confirmar')[1].corpo)")
    expect(el('status')).to_contain_text('Fim da consulta'); assert page.evaluate('window.refreshes')==0
    el('fechar').click(); expect(el('painel')).not_to_be_visible(); assert page.evaluate('window.refreshes')==1
    print('PASS reenvio explicitamente autorizado, mesma confirmação, próxima prévia automática e totais acumulados')
    assert not errors, errors
    browser.close()
