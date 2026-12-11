"""Chromium real, markup/CSS do index e métodos reais; backend simulado, sem rede."""
from pathlib import Path
from bs4 import BeautifulSoup
from playwright.sync_api import sync_playwright
import os

root=Path(__file__).resolve().parents[1]
soup=BeautifulSoup((root/'index.php').read_text(), 'html.parser')
styles=[x['href'].split('?')[0] for x in soup.select('link[rel=stylesheet]') if x['href'].startswith('css/')]
markup=''.join(str(x) for x in soup.select('dialog,.offcanvas,#backdrop,#busca-global-overlay,.gantt-dia-overlay'))
assert 'loja-mapa-local' not in markup and 'loja-mapa-canvas' not in markup
assert 'mapa-local-v9820.js' not in (root/'index.php').read_text()
source=(root/'js/app.js').read_text().split('// Sidebar pronta no DOMContentLoaded')[0]
assert source.rstrip().endswith('};')
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH','/usr/bin/chromium'),args=['--no-sandbox'])
    page=browser.new_page(reduced_motion='reduce')
    errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
    import re
    def css(name):
        target=root/name
        return re.sub(r"@import url\(['\"]?([^'\")]+)['\"]?\);",lambda m:css(str((target.parent/m.group(1)).relative_to(root))) if (target.parent/m.group(1)).is_file() else "",target.read_text())
    page.route('**/*',lambda route:route.abort())
    page.set_content('<!doctype html><html><head><meta charset="UTF-8"><style>'+ '\n'.join(css(x) for x in styles)+'</style></head><body>'+markup+'</body></html>');page.add_script_tag(content=source);page.add_script_tag(path=str(root/'js/lojas.js'))
    page.evaluate('''()=>{app.session={perfil_acesso:'admin',sigla_cd:'CDFT'};app._canOpenView=()=>true;app.showToast=(msg)=>{window.lastToast=msg};app.loadRotas=async()=>{};}''')
    page.evaluate("""()=>{window.calls=[];app.frotaPlanejamento={escalas:[],pendencias:[{id:91,id_rota:'R1',data_escala:'2090-12-20',status_escala:'Extra Pendente',id_motorista_db:null,id_veiculo_db:null}]};app.carregarFrota=async()=>{};app._fetchJson=async(url,opt)=>{calls.push([url,opt?.body]);return url.includes('candidatos')?{veiculos:[{id:12,placa:'ABC1234',tipo_descricao:'CARRETA',prioridade:'Primaria'}]}:{status:'sucesso',msg:'Salvo'};};window.confirm=()=>true;}""")
    page.evaluate('()=>app.abrirTrocaVeiculoPorId(91)')
    dlg=page.locator('#drawer-troca-veiculo');assert dlg.is_visible()
    dlg.locator('#troca-veic-select').select_option('12')
    page.evaluate('()=>app._alterarVeiculoFrota(12)')
    assert page.evaluate("JSON.parse(calls[1][1]).id_escala===91 && JSON.parse(calls[1][1]).id_veiculo===12")
    assert not dlg.is_visible() and not errors,errors
    print('PASS atribuição manual de placa sem motorista: abertura, seleção, POST e fechamento')
    browser.close()
