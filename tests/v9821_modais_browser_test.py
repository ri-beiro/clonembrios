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
    ids=page.locator('dialog,.offcanvas').evaluate_all('els=>els.map(e=>[e.id,e.tagName])')
    n=0
    for w,h in [(1859,800),(1366,768),(390,680),(640,480)]:
        page.set_viewport_size({'width':w,'height':h})
        for id,tag in ids:
            result=page.evaluate('''async ([id,tag])=>{const e=document.getElementById(id);if(tag==='DIALOG')e.showModal();else app.openDrawer(id);await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)));const r=e.getBoundingClientRect();const result={x:r.x,y:r.y,w:r.width,h:r.height,centerX:Math.abs(r.x+r.width/2-innerWidth/2),centerY:Math.abs(r.y+r.height/2-innerHeight/2),visible:getComputedStyle(e).visibility,opacity:getComputedStyle(e).opacity,trans:getComputedStyle(e).transition, rules:[...document.styleSheets].flatMap(s=>[...s.cssRules]).filter(r=>r.selectorText&&e.matches(r.selectorText)&&r.style.visibility).map(r=>[r.selectorText,r.style.visibility]),cls:e.className,profile:app.session.perfil_acesso,owner:e.dataset.ownerProfile,allowed:app._canOpenView(e.dataset.ownerView)};if(tag==='DIALOG')e.close();else app.fecharDrawer(id);return result;}''',[id,tag])
            assert result['visible']=='visible' and result['w']>0 and result['h']>0 and result['centerX']<=2 and result['centerY']<=2 and result['x']>=-1 and result['y']>=-1 and result['x']+result['w']<=w+1 and result['y']+result['h']<=h+1,(id,w,h,result)
            n+=1
    print(f'PASS {n} verificações de geometria ({len(ids)} modais × 4 viewports)')
    page.set_viewport_size({'width':1859,'height':800})
    page.evaluate('''()=>{window.calls=[];const p={sigla:'SPV',linha:203,chave:'key',original:{dia_entrega:'4F',data:'2026-12-24',hora:'20:00:00',endereco:'Endereço original'},valores:{data:'',hora:'20:00:00',endereco:'Endereço original',dia_entrega:''}};window.fetch=async(url,opt)=>{calls.push([url,opt?.body]);return {ok:true,json:async()=>url.includes('rascunho')?{status:'sucesso',id:'AC299M',token:'t',motivos:['Recorrência pendente'],dia:'',grupo:'Entrega C',liberar:true,paradas:[p,{...p,sigla:'VVS',linha:204,chave:'key2'}]}:{status:'sucesso',msg:'Salvo'}}};}''')
    page.evaluate('()=>app.regularizarRotaV9820("AC299M")');dlg=page.locator('#modal-regularizacao-v9820');assert dlg.is_visible();assert dlg.locator('fieldset').count()==2
    for w,h in [(1859,800),(390,680),(640,480)]:
        page.set_viewport_size({'width':w,'height':h})
        info=dlg.evaluate('''e=>{let b=e.querySelector('.reg-corpo'),f=e.querySelector('.reg-rodape'),r=e.getBoundingClientRect(),fr=f.getBoundingClientRect();b.scrollTop=b.scrollHeight;return {center:Math.abs(r.x+r.width/2-innerWidth/2)+Math.abs(r.y+r.height/2-innerHeight/2),scroll:b.scrollTop,available:b.clientHeight,footer:fr.bottom<=r.bottom+1&&fr.top>=r.top,overflow:b.scrollWidth>b.clientWidth+1};}''')
        assert info['center']<=3 and info['scroll']>0 and info['available']>0 and info['footer'] and not info['overflow'],(w,h,info)
    dlg.locator('button[type=submit]').click();assert not dlg.is_visible();assert page.evaluate('JSON.parse(calls[1][1]).paradas.length===2');print('PASS regularização real: rolagem interna, rodapé acessível e payload preservado')
    page.evaluate('()=>app.abrirCadastroLoja()');loja=page.locator('#modal-loja');assert loja.is_visible()
    loja.locator('#loja-lat').fill('-23.5');loja.locator('#loja-lng').fill('-46.6');loja.locator('#loja-km').fill('80');loja.locator('#loja-minutos').fill('60');loja.locator('#loja-confirmar-localizacao').check();loja.locator('#loja-confirmar-metricas').check();loja.locator('#loja-endereco').fill('Novo endereço')
    assert all(loja.locator('#loja-'+x).input_value()=='' for x in ['lat','lng','km','minutos']);assert not loja.locator('#loja-confirmar-localizacao').is_checked() and not loja.locator('#loja-confirmar-metricas').is_checked();assert not errors,errors
    page.evaluate('()=>app.fecharDrawer("modal-loja")');print('PASS cadastro de loja sem GeoJSON, limpeza de métricas e confirmações mantidas')
    print('PASS sem erros JavaScript durante os cenários')
    browser.close()
