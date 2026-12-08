"""V98.16: modal real, API simulada, erro HTTP 200 após progresso persistido."""
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
root=Path(__file__).resolve().parents[1]
s=(root/'index.php').read_text();start=s.index('<dialog id="modal-malha-v985"');modal=s[start:s.index('</dialog>',start)+9]
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path='/usr/bin/chromium',args=['--no-sandbox']);page=browser.new_page()
    page.set_content(modal);page.add_script_tag(path=str(root/'js/malha-v985.js'))
    page.evaluate('''()=>{window.calls=[];window.held=[];window.fetch=(url,opt)=>new Promise(resolve=>{calls.push([url,opt.body?JSON.parse(opt.body):null]);held.push(resolve);});window.app={API_URL:'/api',session:{sigla_cd:'CDFT'}};}''')
    def calls():return page.evaluate('window.calls')
    def respond(data=None,invalid=False):page.evaluate('([d,bad])=>held.shift()({ok:true,status:200,headers:{get:n=>n==="Content-Type"?(bad?"text/html":"application/json"):"abc123"},json:async()=>{if(bad)throw new Error("invalid JSON");return d;}})',[data,invalid])
    def count(n):page.wait_for_function(f'calls.length==={n}')
    def etapa(n,e):count(n);assert calls()[-1][1]['etapa']==e
    def st(f1,f2,f3,mot,veh,report=True):
        r={'status':'sucesso','revisao':1,'ativada':True,'trava_ocupada':False,'concluido':f3==10,'progresso':{'total':10,'fase1':f1,'fase2':f2,'fase3':f3,'motoristas':mot,'veiculos':veh,'canceladas':1,'sem_motorista':9-mot,'sem_veiculo':9-veh}}
        if report:r['relatorio']={'resumo':{'rotas_alteradas':5},'pendentes':{'R1':['pendência de teste']}}
        return r
    page.evaluate('()=>{void MalhaV985.consultar(app);}')
    count(1);respond({'status':'sucesso','revisoes':[{'id':1,'vigencia':'2026-12-08','motivo':'teste','ativado_em':'2026-12-08 17:01:23'}]})
    page.get_by_role('button',name='Retomar replanejamento',exact=True).click();etapa(2,'estado');respond(st(2,1,1,1,0));etapa(3,'lote');respond(st(5,1,1,4,0,False));etapa(4,'lote')
    expect(page.locator('[data-malha-revisoes-lista]')).to_contain_text('4 com motorista');expect(page.locator('[data-malha-revisoes-lista]')).to_contain_text('Rotas pendentes');print('PASS progresso compacto sem perder relatório anterior')
    respond(invalid=True);etapa(5,'estado');respond(st(7,1,1,6,0));expect(page.locator('[data-malha-revisao-status]')).to_contain_text('HTTP 200, text/html, referência abc123');expect(page.locator('[data-malha-revisoes-lista]')).to_contain_text('6 com motorista');assert len(calls())==5;print('PASS HTML 200: concilia progresso após falha e não repete escrita')
    page.get_by_role('button',name='Consultar estado',exact=True).click();etapa(6,'estado');respond(st(7,1,1,6,0));expect(page.locator('[data-malha-revisao-status]')).to_contain_text('replanejamento pendente');assert len(calls())==6
    page.get_by_role('button',name='Publicar / retomar',exact=True).click();etapa(7,'estado');respond(st(7,1,1,6,0));etapa(8,'lote');respond(st(10,10,10,8,7,False));expect(page.locator('[data-malha-revisao-status]')).to_contain_text('replanejamento concluídos');expect(page.locator('[data-malha-revisoes-lista]')).to_contain_text('Rotas pendentes');assert all(c[1] is None or c[1].get('etapa') in ('estado','lote') for c in calls());print('PASS retoma revisão ativada sem republicar ou importar')
    browser.close()
