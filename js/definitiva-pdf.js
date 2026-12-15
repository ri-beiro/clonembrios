// js/definitiva-pdf.js — MBEscala V98.24
// Leitura do PDF da definitiva no navegador (o arquivo não é enviado ao servidor;
// só as rotas lidas). Porta da lógica do Gerador de Programação (core-logic.js):
// blocos de rota por coordenada, lojas com dia/hora de entrega e caixas,
// linha "Carregamento: <dia> HH:MM ... Tipo de Veículo: XXX", "Faturamento:" e
// "CD:" no nível do documento, dia da semana resolvido a partir do faturamento,
// tabela prefixo → CD → transportadora e regra de carregamento (DTHCARREG).
(function (global) {
    'use strict';

    // ── Tabelas de referência (copiadas do gerador de programação) ──
    const PREFIXO_CD_TRANSPORTADORA = [
        ['SP','CDFT','MARTIN BROWER'],['LT','CDFT','MARTIN BROWER'],['RP','CDFT','MARTIN BROWER'],['NO','CDFT','MARTIN BROWER'],
        ['SJ','CDFT','MARTIN BROWER'],['SO','CDFT','MARTIN BROWER'],['CP','CDJD','MARTIN BROWER'],['ON','CDFT','MARTIN BROWER'],
        ['ZL','CDJC','MARTIN BROWER'],['AC','CDJC','PRODELOG'],['AB','CDJC','MARTIN BROWER'],['VP','CDJC','MARTIN BROWER'],
        ['LN','CDJC','MARTIN BROWER'],['SF','CDRJ','MARTIN BROWER'],['SR','CDRJ','MARTIN BROWER'],['NF','CDRJ','MARTIN BROWER'],
        ['RJ','CDRJ','MARTIN BROWER'],['MG','CDMG','PRODELOG'],['CS','CDMG','PRODELOG'],['BS','CDMG','PRODELOG'],
        ['MC','CDMG','PRODELOG'],['ES','CDES','LOGMAM'],['BA','CDBA','PRODELOG'],['TO','CDDF','SGT'],['DF','CDDF','SGT'],
        ['GO','CDGO','SGT'],['MT','CDMT','SGT'],['ML','CDMT','SGT'],['TM','CDJC','SGT'],['SM','CDJC','PRODELOG'],
        ['RL','CDRJ','MARTIN BROWER'],['IG','CDMG','PRODELOG'],['MS','CDJC','SGT'],['MD','CDJC','SGT'],['RO','CDJC','PRODELOG'],
        ['NT','CDJD','MARTIN BROWER'],['CE','CDCE','PRODELOG'],['PE','CDNE','MARTIN BROWER'],['RN','CDNE','MARTIN BROWER'],
        ['AL','CDNE','MARTIN BROWER'],['PI','CDPI','PRODELOG'],['PN','CDPR','MARTIN BROWER'],['SC','CDPR','MARTIN BROWER'],
        ['NP','CDPR','MARTIN BROWER'],['RS','CDRS','PRODELOG'],['GS','CDJC','SGT'],['JF','CDRJ','MARTIN BROWER'],
        ['PB','CDNE','MARTIN BROWER'],['PA','CDPI','PRODELOG'],['CR','CDNE','MARTIN BROWER'],['SE','CDNE','MARTIN BROWER'],
        ['MA','CDPI','PRODELOG'],
    ];
    const REGRAS_CARREGAMENTO = (() => {
        const jc = [
            [['BA'],1,'23:00'],[['DF'],1,'23:00'],[['TO'],1,'23:00'],[['ES'],1,'23:00'],[['GO'],1,'23:00'],
            [['GO*96F','GO*96M'],3,'23:00'],[['LT','SP','VP','ZL'],null,null],[['NO','RP','SJ'],1,'13:00'],
            [['CP','PC','SO'],1,'23:00'],[['MC','CS','SM'],1,'23:00'],[['TM'],1,'11:00'],[['BS'],2,'23:00'],
            [['MG','IG'],1,'23:00'],[['ML'],1,'23:00'],[['MT'],1,'23:00'],[['RJ'],1,'23:00'],
            [['NF','SF','SR','RL','JF'],1,'21:00'],[['RO'],3,'23:00'],
        ];
        const regras = [];
        for (const cd of ['JC', 'GR']) {
            for (const [nomenclaturas, dias, hora] of jc) {
                regras.push(dias === null ? {cdFat: cd, nomenclaturas, seguePreliminar: true}
                    : {cdFat: cd, nomenclaturas, diasAntesEntrega: dias, hora});
            }
        }
        regras.push({cdFat: 'JC', nomenclaturas: ['AC4'], diasAntesEntrega: 6, hora: '10:00'});
        regras.push({cdFat: 'JC', nomenclaturas: ['AC5'], diasAntesEntrega: 10, hora: '10:00'});
        regras.push({cdFat: 'NE', nomenclaturas: ['CE'], diasAntesEntrega: 1, hora: '23:00'});
        regras.push({cdFat: 'NE', nomenclaturas: ['PI'], diasAntesEntrega: 1, hora: '23:00'});
        regras.push({cdFat: 'NE', nomenclaturas: ['MA','PA','AP','ST'], diasAntesEntrega: 2, hora: '23:00'});
        regras.push({cdFat: 'NE', nomenclaturas: ['SE'], diasAntesEntrega: 1, hora: '23:00'});
        regras.push({cdFat: 'PR', nomenclaturas: ['RS'], diasAntesEntrega: 1, hora: '23:00'});
        regras.push({cdFat: 'PR', nomenclaturas: ['NP','SC','PN'], diasAntesEntrega: 1, hora: '21:00'});
        regras.push({cdFat: 'FT', origemCondicional: 'CDJD', diasAntesEntrega: 1, hora: '23:00'});
        return regras;
    })();

    // ── Datas (BR: domingo=1 … sábado=7) ──
    function parseDataFaturamento(str) {
        const m = String(str || '').trim().match(/^(\d{2})\/(\d{2})\/(\d{2}|\d{4})$/);
        if (!m) return null;
        let ano = parseInt(m[3], 10);
        if (m[3].length === 2) ano = ano < 70 ? 2000 + ano : 1900 + ano;
        const d = new Date(Date.UTC(ano, parseInt(m[2], 10) - 1, parseInt(m[1], 10)));
        return d.getUTCDate() === parseInt(m[1], 10) ? d : null;
    }
    function proximoDiaSemana(ancora, brDow) {
        const diff = ((brDow - 1) - ancora.getUTCDay() + 7) % 7;
        return new Date(ancora.getTime() + diff * 86400000);
    }
    function iso(d) { return d ? d.toISOString().slice(0, 10) : null; }
    function parseDiaSemana(token) {
        const t = String(token == null ? '' : token).trim();
        const n = /^([1-7])\.F$/i.exec(t);
        if (n) return parseInt(n[1], 10);
        if (/^s[aá]b\.?$/i.test(t)) return 7;
        if (/^dom\.?$/i.test(t)) return 1;
        return null;
    }
    function parseDiaHora(items, ini, fim) {
        for (let i = ini; i <= fim && i < items.length; i++) {
            const raw = String(items[i].str || '').trim();
            const junto = /^([1-7]\.F|s[aá]b\.?|dom\.?)\s+(\d{2}:\d{2})$/i.exec(raw);
            if (junto) {
                const dow = parseDiaSemana(junto[1]);
                if (dow != null) return {dow, hora: junto[2], idx: i, horaSeparada: false};
            }
            const dow = parseDiaSemana(raw);
            if (dow != null) {
                const prox = items[i + 1];
                if (prox && /^\d{2}:\d{2}$/.test(String(prox.str || '').trim())) return {dow, hora: prox.str.trim(), idx: i, horaSeparada: true};
            }
        }
        return null;
    }
    function numeroBR(str) {
        if (str == null) return null;
        const s = String(str).trim();
        if (s === '' || s === '-') return null;
        const n = parseFloat(s.replace(/\./g, '').replace(',', '.'));
        return isNaN(n) ? null : n;
    }
    // Colunas Total/Congelado/Resfriado/Seco (CX M3 KG) por coordenada X.
    const FAIXAS = [['total', -Infinity, 305], ['congelado', 305, 401], ['resfriado', 401, 496], ['seco', 496, Infinity]];
    function valoresCategoria(tokens) {
        if (tokens.length >= 3) return {cx: tokens[0], m3: tokens[1], kg: tokens[2]};
        if (tokens.length === 1) return {cx: '0', m3: tokens[0], kg: '0'};
        return {cx: '0', m3: '0', kg: '0'};
    }

    function prefixo(rota) {
        const m = String(rota || '').toUpperCase().match(/^[A-Z]+/);
        return m ? m[0] : String(rota || '').toUpperCase().slice(0, 2);
    }
    function origemPorPrefixo(rota) {
        const p = prefixo(rota);
        const e = PREFIXO_CD_TRANSPORTADORA.find(x => x[0] === p);
        return e ? {prefixo: p, cd: e[1], transportadora: e[2]} : {prefixo: p, cd: null, transportadora: null};
    }
    function regraCarregamento(rota, cdFat, origem) {
        const cd = String(cdFat || '').toUpperCase().trim();
        if (!cd) return null;
        if (cd === 'FT') {
            const r = REGRAS_CARREGAMENTO.find(x => x.cdFat === 'FT' && x.origemCondicional);
            return r && String(origem || '').toUpperCase() === r.origemCondicional ? r : null;
        }
        const rotaUp = String(rota || '').toUpperCase();
        const candidatas = REGRAS_CARREGAMENTO.filter(r => r.cdFat === cd && !r.origemCondicional);
        let melhor = null, tam = -1;
        for (const r of candidatas) for (const n of r.nomenclaturas || []) {
            if (!/[*0-9]/.test(n)) continue;
            const re = new RegExp('^' + n.toUpperCase().replace(/[.+?^${}()|[\]\\]/g, '\\$&').replace(/\*/g, '.*'));
            const t = n.replace(/\*/g, '').length;
            if (re.test(rotaUp) && t > tam) { melhor = r; tam = t; }
        }
        if (!melhor) melhor = candidatas.find(r => (r.nomenclaturas || []).some(n => !/[*0-9]/.test(n) && n.toUpperCase() === prefixo(rota))) || null;
        return melhor && !melhor.seguePreliminar ? melhor : null;
    }

    const LOJA = /^[A-Z0-9]{2,6}(-[A-Z0-9]{1,6})?$/;

    /** Extrai os blocos de rota de um documento pdf.js (mesmas regras do gerador). */
    async function extrairDocumento(pdf, onProgresso) {
        const blocos = [];
        const avisos = [];
        let atual = null;
        let faturamento = null;
        let cdFat = 'FT';
        for (let p = 1; p <= pdf.numPages; p++) {
            const pagina = await pdf.getPage(p);
            const conteudo = await pagina.getTextContent();
            const linhas = new Map();
            for (const item of conteudo.items) {
                if (!item.str || !item.str.trim()) continue;
                const y = Math.round(item.transform[5] * 10) / 10;
                if (!linhas.has(y)) linhas.set(y, []);
                linhas.get(y).push({x: item.transform[4], str: item.str.trim()});
            }
            const ys = [...linhas.keys()].sort((a, b) => b - a);
            for (const y of ys) {
                const items = linhas.get(y).sort((a, b) => a.x - b.x);
                const linha = items.map(i => i.str).join(' ');
                const fat = linha.match(/Faturamento:\s*(\d{2}\/\d{2}\/\d{2,4})/);
                if (fat) faturamento = fat[1];
                const cd = linha.match(/CD:\s*([A-Z0-9]{2,5})/);
                if (cd) cdFat = cd[1];
                if (items.length >= 2 && Math.abs(items[0].x - 29) < 6 && linha.includes('Total') && linha.includes('Congelado') && linha.includes('Resfriado')) {
                    atual = {rota: items[0].str.toUpperCase(), pagina: p, faturamento, cdFat, carregDow: null, carregHora: null,
                        tipoVeiculo: null, transportadoraPdf: null, lojas: []};
                    blocos.push(atual);
                    continue;
                }
                if (atual) {
                    const tr = linha.match(/Transportador(?:a)?\s*:\s*(.+?)(?=\s+(?:Tipo de Ve|Carregamento|Faturamento|CD|Placa|Motorista|Rota|Total)[^:]*:|$)/i);
                    if (tr && tr[1].trim()) atual.transportadoraPdf = tr[1].trim();
                }
                const carga = linha.match(/Carregamento:\s*(\S+)\s+(\d{2}:\d{2})/);
                if (carga && atual) {
                    const dow = parseDiaSemana(carga[1]);
                    if (dow != null) { atual.carregDow = dow; atual.carregHora = carga[2]; }
                    const tipo = linha.match(/Tipo de Ve[ií]culo:\s*(\S+)/i);
                    if (tipo) atual.tipoVeiculo = tipo[1];
                    continue;
                }
                if (atual && items.length >= 8 && Math.abs(items[0].x - 20) < 6) {
                    const loja = items[0].str.toUpperCase();
                    if (!LOJA.test(loja)) continue;
                    const dh = parseDiaHora(items, 1, 3);
                    if (!dh) continue;
                    const cauda = items.slice(dh.idx + (dh.horaSeparada ? 2 : 1));
                    const faixas = {total: [], congelado: [], resfriado: [], seco: []};
                    for (const it of cauda) {
                        const f = FAIXAS.find(b => it.x >= b[1] && it.x < b[2]);
                        if (f) faixas[f[0]].push(it.str);
                    }
                    if (!faixas.total.length) {
                        avisos.push(`Página ${p}, rota ${atual.rota}, loja ${loja}: caixas não encontradas.`);
                        continue;
                    }
                    const t = valoresCategoria(faixas.total);
                    atual.lojas.push({sigla: loja, dow: dh.dow, hora: dh.hora,
                        caixas: numeroBR(t.cx), m3: numeroBR(t.m3), kg: numeroBR(t.kg)});
                }
            }
            if (onProgresso) onProgresso(p, pdf.numPages);
        }
        return {blocos, avisos};
    }

    /** Resolve datas e consolida por rota (rotas repetidas no PDF são unidas). */
    function consolidar(blocos, avisos) {
        const porRota = new Map();
        let faturamentoDoc = null;
        for (const b of blocos) {
            const fat = parseDataFaturamento(b.faturamento);
            if (!fat) { avisos.push(`Rota ${b.rota}: faturamento não identificado; rota ignorada.`); continue; }
            if (!b.lojas.length) { avisos.push(`Rota ${b.rota}: nenhuma loja lida.`); continue; }
            faturamentoDoc = faturamentoDoc || iso(fat);
            const lojas = b.lojas.map(l => ({sigla: l.sigla, data: iso(proximoDiaSemana(fat, l.dow)), hora: l.hora,
                caixas: l.caixas == null ? null : Math.round(l.caixas), m3: l.m3, kg: l.kg}));
            const chave = b.rota;
            if (!porRota.has(chave)) {
                const origem = origemPorPrefixo(b.rota);
                porRota.set(chave, {rota: b.rota, faturamento: iso(fat), cd_faturamento: b.cdFat, origem_cd: origem.cd,
                    transportadora: origem.transportadora, transportadora_pdf: b.transportadoraPdf, tipo_veiculo: b.tipoVeiculo,
                    _carregDow: b.carregDow, _carregHora: b.carregHora, _fat: fat, lojas: []});
            } else {
                avisos.push(`Rota ${b.rota} aparece mais de uma vez no PDF; lojas unidas.`);
            }
            porRota.get(chave).lojas.push(...lojas);
        }
        const viagens = [];
        for (const v of porRota.values()) {
            v.lojas.sort((a, b) => (a.data + a.hora).localeCompare(b.data + b.hora));
            // Carregamento único por rota: regra DTHCARREG ancorada na 1ª entrega, senão a preliminar do PDF.
            const primeira = new Date(v.lojas[0].data + 'T00:00:00Z');
            const regra = regraCarregamento(v.rota, v.cd_faturamento, v.origem_cd);
            if (regra) {
                v.carregamento = {data: iso(new Date(primeira.getTime() - regra.diasAntesEntrega * 86400000)), hora: regra.hora, fonte: 'regra'};
            } else if (v._carregDow) {
                v.carregamento = {data: iso(proximoDiaSemana(v._fat, v._carregDow)), hora: v._carregHora, fonte: 'pdf'};
            } else {
                v.carregamento = null;
            }
            delete v._carregDow; delete v._carregHora; delete v._fat;
            viagens.push(v);
        }
        viagens.sort((a, b) => a.rota.localeCompare(b.rota, undefined, {numeric: true}));
        return {faturamento: faturamentoDoc, viagens};
    }

    let pdfjs = null;
    async function carregarPdfJs() {
        if (pdfjs) return pdfjs;
        const base = new URL('js/vendor/', document.baseURI).href;
        pdfjs = await import(base + 'pdf.min.js?v=6.2.108');
        pdfjs.GlobalWorkerOptions.workerSrc = base + 'pdf.worker.min.js?v=6.2.108';
        return pdfjs;
    }

    async function ler(arrayBuffer, onProgresso) {
        const lib = await carregarPdfJs();
        const pdf = await lib.getDocument({data: new Uint8Array(arrayBuffer)}).promise;
        try {
            const {blocos, avisos} = await extrairDocumento(pdf, onProgresso);
            const r = consolidar(blocos, avisos);
            return {paginas: pdf.numPages, blocos: blocos.length, faturamento: r.faturamento, viagens: r.viagens, avisos};
        } finally {
            pdf.destroy && pdf.destroy();
        }
    }

    global.DefinitivaPdf = {ler, extrairDocumento, consolidar, regraCarregamento, origemPorPrefixo, parseDiaSemana};
})(typeof window !== 'undefined' ? window : globalThis);
