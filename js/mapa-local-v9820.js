/* Visualizador offline: arquivo GeoJSON do usuário, sem tiles, geocodificação ou tráfego de rede. */
(function(root){'use strict';
    let linhas=[],pontos=[],limites=null;
    const byId=id=>document.getElementById(id);
    function numero(v,lim){if(v==null||String(v).trim()==='')return null;const n=Number(String(v).replace(',','.'));return Number.isFinite(n)&&Math.abs(n)<=lim?n:null;}
    function extrair(geo){
        const ls=[],ps=[];let n=0;
        const ponto=p=>{if(!Array.isArray(p)||p.length<2||typeof p[0]!=='number'||typeof p[1]!=='number'||!Number.isFinite(p[0])||!Number.isFinite(p[1])||Math.abs(p[0])>180||Math.abs(p[1])>90)throw new Error('GeoJSON deve usar coordenadas WGS84 válidas.');if(++n>120000)throw new Error('Mapa acima do limite de 120 mil pontos.');return [p[0],p[1]];};
        const linha=a=>{if(!Array.isArray(a))throw new Error('Geometria inválida.');ls.push(a.map(ponto));};
        const geom=(g,depth=0)=>{if(!g)return;if(depth>12)throw new Error('Geometria muito aninhada.');switch(g.type){case 'FeatureCollection':if(!Array.isArray(g.features))throw new Error('GeoJSON inválido.');g.features.forEach(x=>geom(x,depth+1));break;case 'Feature':geom(g.geometry,depth+1);break;case 'GeometryCollection':g.geometries.forEach(x=>geom(x,depth+1));break;case 'Point':ps.push(ponto(g.coordinates));break;case 'MultiPoint':g.coordinates.forEach(x=>ps.push(ponto(x)));break;case 'LineString':linha(g.coordinates);break;case 'MultiLineString':case 'Polygon':g.coordinates.forEach(linha);break;case 'MultiPolygon':g.coordinates.forEach(x=>x.forEach(linha));break;default:throw new Error('Tipo de geometria não suportado.');}};
        geom(geo);if(!n)throw new Error('Arquivo sem geometria.');return {linhas:ls,pontos:ps};
    }
    function desenhar(){
        const c=byId('loja-mapa-canvas'),status=byId('loja-mapa-status');if(!c||!status)return;
        const ctx=c.getContext('2d');const w=c.width,h=c.height;ctx.clearRect(0,0,w,h);ctx.fillStyle='#eff3f5';ctx.fillRect(0,0,w,h);ctx.fillStyle='#34495e';ctx.font='13px sans-serif';
        const lat=numero(byId('loja-lat').value,90),lng=numero(byId('loja-lng').value,180);limites=null;
        if(!linhas.length&&!pontos.length){ctx.fillText('Sem base cartográfica local.',12,24);ctx.fillText(lat!==null&&lng!==null?`Ponto informado: ${lat}, ${lng}`:'Informe as coordenadas ou carregue um GeoJSON.',12,46);status.textContent='Sem mapa: coordenadas não verificadas geograficamente pelo sistema.';return;}
        let minX=180,maxX=-180,minY=90,maxY=-90;const incluir=([x,y])=>{minX=Math.min(minX,x);maxX=Math.max(maxX,x);minY=Math.min(minY,y);maxY=Math.max(maxY,y);};linhas.forEach(l=>l.forEach(incluir));pontos.forEach(incluir);
        if(maxX-minX>180){status.textContent='Mapa cruza antimeridiano: use recorte local.';return;}
        const fora=lat!==null&&lng!==null&&(lng<minX||lng>maxX||lat<minY||lat>maxY);
        const dx=Math.max(maxX-minX,0.0001),dy=Math.max(maxY-minY,0.0001);const s=Math.min((w-28)/dx,(h-28)/dy);const cx=(minX+maxX)/2,cy=(minY+maxY)/2;limites={s,cx,cy,minX,maxX,minY,maxY};
        const pt=([x,y])=>[w/2+(x-cx)*s,h/2-(y-cy)*s];ctx.strokeStyle='#71869a';ctx.lineWidth=1.2;linhas.forEach(l=>{ctx.beginPath();l.forEach((p,i)=>{const [x,y]=pt(p);if(i)ctx.lineTo(x,y);else ctx.moveTo(x,y);});ctx.stroke();});ctx.fillStyle='#71869a';pontos.forEach(p=>{const [x,y]=pt(p);ctx.beginPath();ctx.arc(x,y,2,0,2*Math.PI);ctx.fill();});
        if(lat!==null&&lng!==null&&!fora){const [x,y]=pt([lng,lat]);ctx.fillStyle='#b32632';ctx.beginPath();ctx.arc(x,y,5,0,2*Math.PI);ctx.fill();}
        status.textContent=fora?'Ponto fora do recorte local. Verifique a referência.':'Mapa fornecido pelo usuário. Clique dentro do recorte para posicionar; confirme manualmente.';
    }
    function reset(){linhas=[];pontos=[];limites=null;desenhar();}
    function instalar(){const input=byId('loja-mapa-local'),c=byId('loja-mapa-canvas');if(!input||!c)return;
        input.onchange=async()=>{try{const f=input.files[0];if(!f){reset();return;}if(f.size>5*1024*1024)throw new Error('GeoJSON acima de 5 MB. Use um recorte local.');const d=extrair(JSON.parse(await f.text()));linhas=d.linhas;pontos=d.pontos;desenhar();}catch(e){reset();byId('loja-mapa-status').textContent=e.message;}};
        c.onclick=e=>{if(!limites)return;const r=c.getBoundingClientRect(),{s,cx,cy,minX,maxX,minY,maxY}=limites;const x=cx+((e.clientX-r.left)*c.width/r.width-c.width/2)/s,y=cy-((e.clientY-r.top)*c.height/r.height-c.height/2)/s;if(x<minX||x>maxX||y<minY||y>maxY)return;byId('loja-lat').value=y.toFixed(7);byId('loja-lng').value=x.toFixed(7);byId('loja-lat').dispatchEvent(new Event('input'));desenhar();};
    }
    root.MBEMapaLocal={reset,desenhar,extrair};if(typeof document!=='undefined')instalar();if(typeof module!=='undefined')module.exports={extrair,numero};
})(typeof window!=='undefined'?window:globalThis);
