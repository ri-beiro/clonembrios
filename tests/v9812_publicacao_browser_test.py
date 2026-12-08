"""V98.15: modal real, API simulada; um clique e retomada explícita."""
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
root=Path(__file__).resolve().parents[1]
s=(root/'index.php').read_text();start=s.index('<dialog id="modal-malha-v985"');modal=s[start:s.index('</dialog>',start)+9]
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path='/usr/bin/chromium',args=['--no-sandbox']);page=browser.new_page()
    page.set_content(modal);page.add_script_tag(path=str(root/'js/malha-v985.js'))
    page.evaluate('''()=>{window.calls=[];window.held=[];window.fetch=(url,opt)=>new Promise(resolve=>{calls.push([url,opt.body?JSON.parse(opt.body):null]);held.push(resolve);});window.app={API_URL:'/api',session:{sigla_cd:'CDFT'}};}''')
    def calls():return page.evaluate('window.calls')
    def respond(data=None,status=200):page.evaluate('([d,s])=>held.shift()({ok:s===200,status:s,json:async()=>{if(s===504)throw new Error("invalid JSON");return d;}})',[data,status])
    def count(n):page.wait_for_function(f'calls.length==={n}')
    def etapa(n,e):count(n);assert calls()[-1][1]['etapa']==e
    def prep(lotes,reg):return {'status':'sucesso','ativada':False,'revisao':1,'hash':'hash','preparacao':{'lotes':lotes,'total':2,'registros':reg,'total_registros':75},'resumo':{'rotas_alteradas':75},'bloqueios_globais':[]}
    livre={'status':'sucesso','ativada':False,'trava_ocupada':False}
    state={'status':'sucesso','ativada':True,'concluido':False,'progresso':{'total':2,'fase1':1,'fase2':1,'fase3':1,'motoristas':1,'veiculos':0,'canceladas':0,'sem_motorista':1,'sem_veiculo':2},'relatorio':{'resumo':{}}}
    final={**state,'concluido':True,'progresso':{**state['progresso'],'fase1':2,'fase2':2,'fase3':2}}
    # New upload: diagnose only until explicit click, then no extra confirmation.
    page.evaluate('()=>{void MalhaV985.mostrar(app,{rotas:[],paradas:0});}')
    count(1);respond({'status':'sucesso','somente_leitura':True,'resumo':dict(rotas_planilha=521,paradas=1132,novas=50,existentes=471,ausentes_ativas=25,terceirizadas=2,com_impedimentos=544,com_calculo=455),'itens':[],'token_revisao':'token','data_banco':'2026-12-08'})
    expect(page.locator('[data-malha-revisao]')).to_be_visible();expect(page.locator('[data-malha-motivo]')).to_have_value('Atualização da malha operacional CDFT');assert len(calls())==1
    page.locator('[data-malha-registrar]').click();count(2);assert calls()[-1][0].endswith('malha_v987_registrar');respond({'status':'sucesso','revisao':1,'ativada':False})
    etapa(3,'estado');respond(livre);etapa(4,'impacto');respond(prep(0,0));etapa(5,'preparar_lote');respond(prep(1,40));etapa(6,'preparar_lote');respond(prep(2,75));etapa(7,'publicar');respond(state);etapa(8,'lote');respond(final)
    expect(page.locator('[data-malha-revisao-status]')).to_contain_text('replanejamento concluídos');expect(page.locator('[data-malha-status]')).to_contain_text('Nova malha publicada');assert len(calls())==8
    print('PASS novo cadastro: diagnostico somente leitura e um clique ate conclusao')
    # Existing revision. Simulated timeout must not resend a write.
    page.locator('[data-malha-fechar]').click();page.evaluate('()=>{void MalhaV985.consultar(app);}')
    count(9);respond({'status':'sucesso','revisoes':[{'id':1,'vigencia':'2026-12-08','motivo':'teste','ativado_em':None}]})
    expect(page.locator('[data-malha-formulario]')).to_be_hidden();page.get_by_role('button',name='Publicar / retomar',exact=True).click();etapa(10,'estado');respond(livre);etapa(11,'impacto');respond(prep(2,75));etapa(12,'publicar');respond(status=504)
    expect(page.locator('[data-malha-revisao-status]')).to_contain_text('Consulte revisões antes de repetir');assert len(calls())==12
    print('PASS revisao existente: reanalise e publicacao em um clique; 504 sem reenvio')
    page.get_by_role('button',name='Consultar estado',exact=True).click();etapa(13,'estado');respond({**livre,'trava_ocupada':True});expect(page.locator('[data-malha-revisao-status]')).to_contain_text('Trava do CD ocupada');assert len(calls())==13
    page.get_by_role('button',name='Consultar estado',exact=True).click();etapa(14,'estado');respond(state);expect(page.locator('[data-malha-revisao-status]')).to_contain_text('replanejamento pendente');assert len(calls())==14
    page.get_by_role('button',name='Publicar / retomar',exact=True).click();etapa(15,'estado');respond(state);etapa(16,'lote');respond(final);expect(page.locator('[data-malha-revisao-status]')).to_contain_text('replanejamento concluídos');assert len(calls())==16
    print('PASS consulta somente leitura, trava ocupada, retomada sem republicar')
    # Global block is not bypassed by automatic flow.
    page.locator('[data-malha-listar]').click();count(17);respond({'status':'sucesso','revisoes':[{'id':2,'vigencia':'2026-12-08','motivo':'teste','ativado_em':None}]});page.get_by_role('button',name='Publicar / retomar',exact=True).click();etapa(18,'estado');respond(livre);etapa(19,'impacto');respond({'status':'sucesso','bloqueios_globais':['bloqueio de teste']});expect(page.locator('[data-malha-revisao-status]')).to_contain_text('Publicação bloqueada');assert len(calls())==19
    print('PASS bloqueio global preservado')
    browser.close()
