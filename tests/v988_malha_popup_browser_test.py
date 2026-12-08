"""Testa o modal real e worker real em Blob isolado; API simulada, sem banco."""
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
import json, sys
root=Path(__file__).resolve().parents[1]
file=Path(sys.argv[1])
s=(root/'index.php').read_text(); start=s.index('<dialog id="modal-malha-v985"'); modal=s[start:s.index('</dialog>',start)+9]
base=dict(categorias=['MBR-TRU-FT'],dia_atual='Segunda-feira',dia_primeira='Segunda-feira',dia_ultima='Segunda-feira',minutos_atual=120,minutos_propostos=140,escalas_futuras=0,historico=0,pendencias=[],grupo_proposto='Entrega C')
items=[dict(base,id=f'R{i:03}',tipo='alterada') for i in range(101)]
items[-1].update(tipo='nova',pendencias=['revisar R100'])
d=dict(status='sucesso',somente_leitura=True,resumo=dict(rotas_planilha=521,paradas=1132,novas=1,existentes=100,ausentes_ativas=0,terceirizadas=0,com_impedimentos=1,com_calculo=101),itens=items,token_revisao='token-sintetico',data_banco='2026-12-08',propostas_cadastro={'R100':{'grupo':'Entrega C','tipo_veiculo':'TRUCK','dia_sugerido':'Segunda-feira','categoria_status':'correspondencia_direta'}})
# O Chromium deste ambiente bloqueia navegação HTTP. Executar o worker real
# com dependências locais incorporadas em Blob; resolução de URLs no deploy não é testada.
worker=(root/'js/malha-v988-worker.js').read_text().replace("importScripts('xlsx.full.min.js','malha-v985.js?v=98.10');",'')
worker='\n'.join([(root/'js/xlsx.full.min.js').read_text(),(root/'js/malha-v985.js').read_text(),worker])
with sync_playwright() as pw:
        browser=pw.chromium.launch(executable_path='/usr/bin/chromium',args=['--no-sandbox']);page=browser.new_page(accept_downloads=True)
        entrada=s[s.index('<input type="file" id="upload-malha-v985"'):s.index('</button>',s.index('<input type="file" id="upload-malha-v985"'))+9]
        assert 'Subir Cadastro' in entrada and 'handleNovaMalhaV985(event)' in entrada
        page.set_content(modal+entrada);page.add_script_tag(path=str(root/'js/malha-v985.js'))
        for css in ['style.css','mb-soft-ui.css','publicacoes.css','malha-v9810.css']:page.add_style_tag(path=str(root/'css'/css))
        page.add_script_tag(content=(root/'js/app.js').read_text().split('// Sidebar pronta no DOMContentLoaded')[0]+'\nwindow.app=app;')
        page.evaluate('''source=>{const W=window.Worker;window.Worker=function(url){if(!url.includes('malha-v988-worker.js'))throw Error('worker inesperado');const blob=URL.createObjectURL(new Blob([source],{type:'text/javascript'}));const w=new W(blob);const terminate=w.terminate.bind(w);w.terminate=()=>{terminate();URL.revokeObjectURL(blob);};return w;};window.calls=[];window.held=[];window.fetch=(url,opt)=>new Promise(resolve=>{calls.push([url,opt.body?JSON.parse(opt.body):null]);held.push(resolve);});window.app.session={sigla_cd:'CDFT'};window.app.showToast=(msg)=>{window.errorMsg=msg;};}''',worker)
        def calls():return page.evaluate('window.calls')
        def respond(data=None,status=200):page.evaluate('([d,s])=>held.shift()({ok:s===200,status:s,json:async()=>{if(s===504)throw new Error("invalid JSON");return d;}})',[data,status])
        page.locator('#upload-malha-v985').set_input_files(str(file))
        expect(page.locator('#modal-malha-v985')).to_be_visible();expect(page.locator('[data-malha-fechar]')).to_be_disabled()
        expect(page.locator('[data-malha-etapa]')).to_contain_text('Etapa 4/5',timeout=15000)
        assert page.locator('[data-malha-progresso]').get_attribute('value') is None
        assert len(calls())==1 and calls()[0][0].endswith('/importar_excel')
        payload=calls()[0][1];assert payload['validar_apenas'] is True and len(payload['rotas'])==521 and sum(len(r['paradas']) for r in payload['rotas'])==1132
        assert payload['rotas'][0]['paradas'][0]['caixas_previstas_original']==195.43392321716408
        page.keyboard.press('Escape');expect(page.locator('#modal-malha-v985')).to_be_visible()
        assert page.evaluate('MalhaV985.mostrar(app,{rotas:[]}).then(()=>false,e=>e.message.includes("andamento"))')
        t=page.locator('[data-malha-tempo]').inner_text();page.wait_for_timeout(400);assert t!=page.locator('[data-malha-tempo]').inner_text()
        expect(page.locator('[data-malha-download]')).to_be_disabled();expect(page.locator('[data-malha-resultados]')).to_be_hidden()
        print('PASS worker real: 521 rotas, 1.132 paradas, AG original, modal imediato e proteção de concorrência')
        respond(d);expect(page.locator('[data-malha-progresso]')).to_have_attribute('value','5');expect(page.locator('[data-malha-fechar]')).to_be_enabled();expect(page.locator('tbody tr')).to_have_count(50)
        expect(page.locator('[data-malha-historico] li')).to_have_count(5)
        page.locator('[data-malha-aba-relatorio]').click()
        page.locator('[data-malha-proxima]').click();expect(page.locator('tbody tr').first).to_contain_text('R050')
        page.locator('[data-malha-proxima]').click();expect(page.locator('tbody tr')).to_have_count(1)
        page.locator('[data-malha-busca]').fill('R100');expect(page.locator('tbody tr')).to_have_count(1);expect(page.locator('[data-malha-pagina]')).to_contain_text('1/1')
        with page.expect_download() as dl:page.locator('[data-malha-download]').click()
        assert len(json.loads(Path(dl.value.path()).read_text())['itens'])==101
        print('PASS progresso completo, paginação, filtro global e JSON integral')
        # Rolagem somente na lista, rodapé e abas visíveis inclusive em viewport 1024x768.
        page.set_viewport_size({'width':1024,'height':768})
        page.locator('[data-malha-busca]').fill('');expect(page.locator('tbody tr')).to_have_count(50)
        sizes=page.evaluate('''()=>{const d=document.querySelector('#modal-malha-v985'),t=d.querySelector('[data-malha-tabela]'),f=d.querySelector('[data-malha-rodape]');t.scrollTop=400;return {scroll:t.scrollTop,outer:d.scrollTop,footer:f.getBoundingClientRect().bottom,viewport:innerHeight,table:t.clientHeight};}''')
        assert sizes['scroll']>0 and sizes['outer']==0 and sizes['footer']<=sizes['viewport'] and sizes['table']>100, sizes
        page.locator('[data-malha-aba-revisao]').click();expect(page.locator('[data-malha-revisao]')).to_be_visible();expect(page.locator('[data-malha-tabela]')).to_be_hidden()
        print('PASS rolagem interna e rodapé fixo, revisão em aba separada')
        page.locator('[data-malha-vigencia]').fill('2026-12-08');page.locator('[data-malha-motivo]').fill('Teste de revisão');assert page.locator('[data-malha-confirmar]').count()==0;assert page.locator('[aria-label="Dia R100"]').input_value()=='Segunda-feira';page.locator('[data-malha-registrar]').click()
        expect(page.locator('[data-malha-fechar]')).to_be_disabled();expect(page.locator('[data-malha-listar]')).to_be_disabled()
        assert len(calls())==2 and calls()[-1][0].endswith('/malha_v987_registrar')
        assert calls()[-1][1]['fonte']['rotas']==payload['rotas'];assert calls()[-1][1]['fonte']['revisoes_rotas']=={'R100':{'dia':'Segunda-feira','grupo':'Entrega C'}};assert calls()[-1][1]['aceitar_arredondamento'] is True
        respond(status=504)
        expect(page.locator('[data-malha-revisao-status]')).to_contain_text('Consulte revisões antes de repetir');expect(page.locator('[data-malha-fechar]')).to_be_enabled();assert len(calls())==2
        print('PASS registro explícito, fonte intacta, 504 de escrita sem reenvio')
        page.locator('[data-malha-fechar]').click();page.locator('#upload-malha-v985').set_input_files(str(file));expect(page.locator('[data-malha-etapa]')).to_contain_text('Etapa 4/5',timeout=15000)
        respond(status=504);expect(page.locator('[data-malha-status]')).to_contain_text('HTTP 504');expect(page.locator('[data-malha-fechar]')).to_be_enabled();expect(page.locator('[data-malha-resultados]')).to_be_hidden();expect(page.locator('[data-malha-download]')).to_be_disabled();assert len(calls())==3
        print('PASS 504 no diagnóstico: erro visível, sem resultado falso nem nova chamada')
        page.locator('[data-malha-fechar]').click();page.locator('#upload-malha-v985').set_input_files({'name':'invalido.xlsx','mimeType':'application/octet-stream','buffer':b'not excel'});expect(page.locator('[data-malha-status]')).to_contain_text('Diagnóstico não concluído',timeout=15000);expect(page.locator('[data-malha-fechar]')).to_be_enabled();assert len(calls())==3
        print('PASS arquivo inválido não envia solicitação')
        page.locator('[data-malha-fechar]').click();page.evaluate('window.Worker=undefined');page.locator('#upload-malha-v985').set_input_files(str(file));expect(page.locator('[data-malha-status]')).to_contain_text('Leitor em segundo plano indisponível');assert len(calls())==3
        print('PASS worker indisponível: falha explícita sem bloquear a thread principal')
        browser.close()