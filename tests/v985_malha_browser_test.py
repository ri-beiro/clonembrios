"""Modal real no Chromium, API sintética e sem acesso a banco."""
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
root=Path(__file__).resolve().parents[1]
s=(root/'index.php').read_text(); start=s.index('<dialog id="modal-malha-v985"'); modal=s[start:s.index('</dialog>',start)+9]
base=dict(categorias=['MBR-TRU-FT'],dia_atual='Segunda-feira',dia_primeira='Segunda-feira',dia_ultima='Segunda-feira',minutos_atual=120,minutos_propostos=140,escalas_futuras=0,historico=0,pendencias=[])
data=dict(status='sucesso',somente_leitura=True,resumo=dict(rotas_planilha=1,paradas=2,novas=0,existentes=1,ausentes_ativas=1,terceirizadas=0,com_impedimentos=1,com_calculo=1),itens=[dict(base,id='R1',tipo='alterada'),dict(base,id='R2',tipo='ausente',pendencias=['<script>NAO EXECUTAR</script>'])])
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path='/usr/bin/chromium',args=['--no-sandbox']);page=browser.new_page(accept_downloads=True)
    page.set_content(modal);page.add_script_tag(path=str(root/'js/malha-v985.js'))
    page.evaluate('d=>{window.d=d; window.calls=[]; window.app={API_URL:"/api"}; window.fetch=async(url,opts)=>{window.calls.push({url,body:JSON.parse(opts.body)});return{ok:true,status:200,json:async()=>window.d}}}',data)
    page.evaluate('MalhaV985.mostrar(window.app,{rotas:[{id:"R1",paradas:[]}]})')
    expect(page.locator('[data-malha-status]')).to_contain_text('NÃO foi alterada');expect(page.locator('tbody tr')).to_have_count(2)
    calls=page.evaluate('window.calls'); assert len(calls)==1 and calls[0]['url']=='/api/rotas/importar_excel' and calls[0]['body']['validar_apenas'] is True and calls[0]['body']['diagnostico_malha_v985'] is True and 'confirmar' not in calls[0]['body']
    assert page.locator('tbody script').count()==0
    print('PASS diálogo real, POST de diagnóstico apenas e conteúdo escapado')
    page.locator('[data-malha-filtro]').select_option('ausentes');expect(page.locator('tbody tr')).to_have_count(1);expect(page.locator('tbody tr')).to_contain_text('R2')
    page.locator('[data-malha-busca]').fill('nao existe');expect(page.locator('tbody tr')).to_have_count(0)
    with page.expect_download() as info: page.locator('[data-malha-download]').click()
    assert info.value.suggested_filename=='MBEscala_CDFT_Diagnostico_Malha_V985.json'
    print('PASS busca, filtro de ausentes e exportação JSON')
    page.evaluate('window.d={status:"sucesso",somente_leitura:false}; MalhaV985.mostrar(window.app,{rotas:[]}).catch(()=>{})')
    expect(page.locator('[data-malha-status]')).to_contain_text('não concluído');expect(page.locator('[data-malha-download]')).to_be_disabled();assert len(page.evaluate('window.calls'))==2
    print('PASS falha ou resposta que não comprova leitura não libera exportação')
    browser.close()
