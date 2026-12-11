// MBEscala — Fase 2: Cadastro de lojas sem chamadas externas.
// Reutiliza os índices da planilha operacional já interpretados por handleExcelUpload:
// D=CD, I=Rota, J=Loja, AZ/BA/AY/AX/BB=logradouro/número/bairro/cidade/CEP.
(function () {
    'use strict';
    const mensagemUsuario = valor => {
        if (typeof app !== 'undefined' && typeof app.mensagemOperacional === 'function') return app.mensagemOperacional(valor);
        console.warn('[MBEscala] Mensagem de operação', valor);
        return 'Não foi possível concluir a operação. Confira os dados e tente novamente.';
    };

    const esc = s => escHtml(s == null ? '' : s);
    const lim = 25;
    const s = { dados: [], filtrados: [], pagina: 0, editando: null, importacao: null, conciliacao: null,
        offloadTipos: [], offloadLojas: new Map(), offloadAtivo: false, offloadErro: null,
        conciliacaoRef: null, conciliacaoCodigos: [], lojasSeq: 0 };

    async function api(action, body) {
        const init = body == null ? {} : { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) };
        const controller = body == null ? new AbortController() : null;
        const timer = controller ? setTimeout(() => controller.abort(), 45000) : null;
        let response;
        try { response = await fetch(`${app.API_URL}/lojas/${action}`, controller ? {...init, signal:controller.signal} : init); }
        catch (e) { if (e.name === 'AbortError') throw new Error('A consulta de lojas demorou mais que o esperado. Tente novamente.'); throw e; }
        finally { if (timer) clearTimeout(timer); }
        let data;
        try { data = await response.json(); } catch { throw new Error('O servidor devolveu uma resposta inválida.'); }
        if (!response.ok || data.status !== 'sucesso') throw new Error(data.msg || `Falha HTTP ${response.status}`);
        return data;
    }

    async function apiOffload(action, body) {
        const init = body == null ? {} : {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(body)};
        const controller = body == null ? new AbortController() : null;
        const timer = controller ? setTimeout(() => controller.abort(), 45000) : null;
        let response;
        try { response = await fetch(`${app.API_URL}/offload/${action}`, controller ? {...init, signal:controller.signal} : init); }
        catch (e) { if (e.name === 'AbortError') throw new Error('A consulta de offload demorou mais que o esperado. Tente novamente.'); throw e; }
        finally { if (timer) clearTimeout(timer); }
        let data;
        try { data = await response.json(); } catch { throw new Error('Resposta invalida do cadastro de offload.'); }
        if (!response.ok || data.status !== 'sucesso') throw new Error(data.msg || `Falha HTTP ${response.status}`);
        return data;
    }
    function consultarLojaOffload(sigla) { return s.offloadLojas.get(String(sigla || '').trim().toUpperCase()) || null; }
    function obterTipoOffload(id) { return s.offloadTipos.find(t => t.id === Number(id)) || null; }
    function formatoMinutosOffload(v) { return Number.isInteger(v) ? `${v} min` : '—'; }
    function resumoRegraOffload(t) {
        if (!t || !t.ativo || t.regra_id == null) return 'Regra indisponível';
        switch (t.unidade) {
            case 'boxes_per_hour': return `${Number(t.caixas_por_hora).toLocaleString('pt-BR')} caixas/h`;
            case 'seconds_per_box': return `${Number(t.tempo_por_caixa).toLocaleString('pt-BR')} s/caixa`;
            case 'minutes_per_box': return `${Number(t.tempo_por_caixa).toLocaleString('pt-BR')} min/caixa`;
            default: return 'Unidade não confirmada';
        }
    }
    function simularMinutosOffload(caixas, t) {
        if (!t || ![true, 1, '1'].includes(t.ativo) || t.regra_id == null) throw new Error('Tipo sem regra ativa.');
        if (!Number.isInteger(caixas) || caixas < 0 || caixas > 1000000) throw new Error('Informe caixas inteiras de 0 a 1.000.000.');
        const fixosBruto = t.minutos_fixos ?? 0;
        const fixos = Number(fixosBruto);
        if ((typeof fixosBruto !== 'number' && !(typeof fixosBruto === 'string' && /^\d+$/.test(fixosBruto)))
            || !Number.isInteger(fixos) || fixos < 0 || fixos > 1440) throw new Error('Minutos fixos inválidos.');
        // O cadastro usa DECIMAL(12,3)/(12,4). Calcula por inteiros/racionais
        // para a meia unidade exata não cair abaixo do limite em ponto flutuante.
        const decimalEscalado = (valor, casas, campo) => {
            if ((typeof valor !== 'number' && typeof valor !== 'string')
                || (typeof valor === 'string' && valor.trim() === '')) throw new Error(`${campo} não configurado.`);
            const numero = Number(valor);
            if (!Number.isFinite(numero) || numero <= 0) throw new Error(`${campo} precisa ser maior que zero.`);
            if (numero > 999999999999 / (10 ** casas)) throw new Error(`${campo} excede a precisão do cadastro.`);
            const decimal = numero.toFixed(casas);
            if (Number(decimal) !== numero) throw new Error(`${campo} excede a precisão do cadastro.`);
            return BigInt(decimal.replace('.', ''));
        };
        let numerador, divisor;
        if (t.unidade === 'boxes_per_hour') {
            const taxa = decimalEscalado(t.caixas_por_hora, 3, 'Caixas por hora');
            numerador = BigInt(caixas) * 60000n; divisor = taxa;
        } else if (t.unidade === 'seconds_per_box') {
            const taxa = decimalEscalado(t.tempo_por_caixa, 4, 'Segundos por caixa');
            numerador = BigInt(caixas) * taxa; divisor = 600000n;
        } else if (t.unidade === 'minutes_per_box') {
            const taxa = decimalEscalado(t.tempo_por_caixa, 4, 'Minutos por caixa');
            numerador = BigInt(caixas) * taxa; divisor = 10000n;
        } else throw new Error('A unidade de tempo ainda não foi confirmada.');
        const arredondado = (2n * numerador + divisor) / (2n * divisor);
        const total = arredondado + BigInt(fixos);
        if (total > BigInt(Number.MAX_SAFE_INTEGER)) throw new Error('Resultado fora do intervalo.');
        return {variavel: Number(arredondado), fixos, total: Number(total)};
    }
    function valor(id) { const e = document.getElementById(id); return e ? String(e.value ?? '').trim() : ''; }
    function chave(rota, loja) { return `${String(rota).toUpperCase()}|${String(loja).toUpperCase()}`; }

    /** Normalização das colunas: aceita acentos, espaço, underline e abreviações. */
    function coluna(s) {
        return String(s ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]/g, '');
    }

    function mapearExcel(matriz, nomeAba, cdSessao) {
        if (!Array.isArray(matriz) || !matriz.length) throw new Error('Planilha vazia.');
        const headers = (matriz[0] || []).map(coluna);
        const aliases = {
            id_rota: ['idrota','codigorota','rota'],
            sigla_loja: ['siglaloja','codigoloja','loja','restaurante'],
            endereco: ['endereco','enderecocompleto'],
            distancia_km: ['distanciakm','distancia','km','kilometragem','quilometragem'],
            tempo_minutos: ['tempominutos','tempomin','minutos','tempo'],
            sigla_cd: ['siglacd','cd','centrodedistribuicao']
        };
        const indexes = {};
        for (const [k, names] of Object.entries(aliases)) indexes[k] = headers.findIndex(h => names.includes(h));
        const simples = indexes.id_rota >= 0 && indexes.sigla_loja >= 0;
        const retorno = new Map();
        for (let i = 1; i < matriz.length; i++) {
            const row = matriz[i];
            if (!row || !row.length) continue;
            let rota, loja, endereco, km, minutos;
            if (simples) {
                const cd = indexes.sigla_cd >= 0 ? String(row[indexes.sigla_cd] ?? '').trim().toUpperCase() : '';
                if (cd && cd !== cdSessao && `CD${cd}` !== cdSessao) continue;
                rota = String(row[indexes.id_rota] ?? '').trim().toUpperCase();
                loja = String(row[indexes.sigla_loja] ?? '').trim().toUpperCase();
                endereco = indexes.endereco >= 0 ? String(row[indexes.endereco] ?? '').trim() : '';
                km = indexes.distancia_km >= 0 ? String(row[indexes.distancia_km] ?? '').trim() : '';
                minutos = indexes.tempo_minutos >= 0 ? String(row[indexes.tempo_minutos] ?? '').trim() : '';
            } else {
                // Reusa a tradução do Excel completo de cadastro de rotas do MBEscala.
                const cd = String(row[3] ?? '').trim().toUpperCase();
                if (cd !== cdSessao && `CD${cd}` !== cdSessao) continue;
                rota = String(row[8] ?? '').trim().toUpperCase();
                loja = String(row[9] ?? '').trim().toUpperCase();
                endereco = [row[51],row[52],row[50],row[49],row[53]].map(x => String(x ?? '').trim()).filter(Boolean).join(', ');
                // O Excel operacional não fornece km/minutos confiáveis.
                // Não usar duração de rota como se fosse tempo de deslocamento.
                km = ''; minutos = '';
            }
            if (!rota || !loja) continue;
            const k = chave(rota,loja);
            const linha = { id_rota: rota, sigla_loja: loja, endereco, distancia_km: km, tempo_minutos: minutos };
            const anterior = retorno.get(k);
            if (anterior) {
                if (km !== '' && anterior.distancia_km !== '' && km !== anterior.distancia_km)
                    throw new Error(`KM diferente para ${rota}/${loja} em mais de uma linha.`);
                if (minutos !== '' && anterior.tempo_minutos !== '' && minutos !== anterior.tempo_minutos)
                    throw new Error(`Tempo diferente para ${rota}/${loja} em mais de uma linha.`);
                // Deduplicar linhas repetidas, priorizar endereço mais completo.
                if (endereco.length > anterior.endereco.length) anterior.endereco = endereco;
                if (km !== '') anterior.distancia_km = km;
                if (minutos !== '') anterior.tempo_minutos = minutos;
            } else retorno.set(k, linha);
        }
        if (!retorno.size) throw new Error(`Nenhuma loja do CD ${cdSessao} encontrada na planilha '${nomeAba}'.`);
        if (retorno.size > 2500) throw new Error('O limite é de 2500 cadastros por arquivo. Divida a planilha.');
        return [...retorno.values()];
    }

    // Etapa 01 — auditoria de tipos do Excel: operação somente leitura.
    // As listas H:I (atualizada) e A:B (anterior) são confrontadas entre si;
    // a fonte nunca é enviada ao servidor nem gravada no banco.
    const TIPOS_OFFLOAD = {
        shopping: 'Shopping', drivethru: 'Drive-Thru', instore: 'In Store',
        escritorioregional: 'Escritório Regional', escritorioregionalec: 'Escritório Regional',
        quiosque: 'Quiosque'
    };
    function normalizarTipoOffload(valorTipo) {
        const k = coluna(valorTipo);
        return TIPOS_OFFLOAD[k] || null;
    }
    function lerClassificacoes(matriz, colCodigo, colTipo) {
        const dados = new Map(), duplicados = new Set();
        for (let i = 10; i < matriz.length; i++) {
            const row = matriz[i] || [];
            const codigo = String(row[colCodigo] ?? '').trim().toUpperCase();
            if (!/^[A-Z0-9_-]{1,50}$/.test(codigo)) continue;
            const bruto = String(row[colTipo] ?? '').trim();
            const tipo = normalizarTipoOffload(bruto);
            const anterior = dados.get(codigo);
            if (anterior && (anterior.tipo !== tipo || (!tipo && anterior.bruto !== bruto))) duplicados.add(codigo);
            else if (!anterior) dados.set(codigo, { tipo, bruto });
        }
        return { dados, duplicados };
    }
    function lerReferenciaOffload(matriz) {
        if (!Array.isArray(matriz) || matriz.length < 11
            || coluna(matriz[9]?.[0]) !== 'loja' || coluna(matriz[9]?.[1]) !== 'tipo'
            || coluna(matriz[9]?.[7]) !== 'loja' || coluna(matriz[9]?.[8]) !== 'tipo') {
            throw new Error('Formato inesperado: esperadas as listas A:B e H:I na aba Cálculo Offload.');
        }
        const produtividade = new Map();
        for (let i = 2; i < Math.min(8, matriz.length); i++) {
            const tipo = normalizarTipoOffload(matriz[i]?.[7]);
            const capacidade = Number(matriz[i]?.[8]);
            if (tipo && Number.isFinite(capacidade) && capacidade > 0) produtividade.set(tipo, capacidade);
        }
        if (produtividade.size !== 5) throw new Error('Não foi possível validar as cinco produtividades do Excel.');
        return {
            atual: lerClassificacoes(matriz, 7, 8),
            antiga: lerClassificacoes(matriz, 0, 1),
            produtividade
        };
    }
    function gerarConciliaOffload(ref, registros) {
        const agrupadas = new Map();
        for (const r of registros) {
            const codigo = String(r.sigla_loja ?? '').trim().toUpperCase();
            if (!codigo) continue;
            if (!agrupadas.has(codigo)) agrupadas.set(codigo, []);
            agrupadas.get(codigo).push(r);
        }
        const rows = [];
        for (const [codigo, vinculos] of agrupadas) {
            const atual = ref.atual.dados.get(codigo), antiga = ref.antiga.dados.get(codigo);
            const notas = [];
            if (ref.atual.duplicados.has(codigo) || ref.antiga.duplicados.has(codigo)) notas.push('Duplicidade conflitante no Excel');
            if (atual && antiga && atual.tipo && antiga.tipo && atual.tipo !== antiga.tipo) notas.push('Tipos diferentes nas duas listas');
            if (!atual) notas.push(antiga ? 'Apenas na lista antiga' : 'Sem tipo no Excel');
            else if (!atual.tipo) notas.push('Tipo atualizado não reconhecido');
            if (antiga && !antiga.tipo) notas.push('Tipo antigo não reconhecido');
            if (vinculos.some(r => !r.completo)) notas.push('KM/tempo incompletos');
            if (vinculos.some(r => r.divergente)) notas.push('KM/tempo divergentes');
            if (vinculos.some(r => r.sem_rota)) notas.push('Vínculo com rota ausente');
            rows.push({ codigo, atualizado: atual?.tipo ?? (atual?.bruto || ''),
                antigo: antiga?.tipo ?? (antiga?.bruto || ''), vinculos: vinculos.length,
                situacao: notas.length ? notas.join(' • ') : 'Sem pendências', pendente: notas.length > 0 });
        }
        rows.sort((a,b) => a.codigo.localeCompare(b.codigo, 'pt-BR'));
        return { rows, totalAtual:ref.atual.dados.size, totalAntiga:ref.antiga.dados.size,
            lojasSemCache:[...ref.atual.dados.keys()].filter(k=>!agrupadas.has(k)).length,
            produtividade:[...ref.produtividade.entries()] };
    }
    function csvSeguro(campo) {
        let texto = String(campo ?? '');
        // Impede a execução de fórmulas quando o CSV é aberto no Excel.
        if (/^[\s]*[=+@-]/.test(texto)) texto = "'" + texto;
        return '"' + texto.replace(/"/g, '""') + '"';
    }

    Object.assign(app, {
        async carregarDadosOffload() {
            const resumo = document.getElementById('offload-cadastro-resumo');
            try {
                const resposta = await apiOffload('listar');
                s.offloadTipos = resposta.tipos || [];
                s.offloadLojas = new Map((resposta.lojas || []).map(r => [String(r.sigla_loja).toUpperCase(), r]));
                s.offloadAtivo = true;
                s.offloadErro = null;
                const r = resposta.resumo || {};
                if (resumo) resumo.textContent = `Offload: ${r.cadastradas_offload || 0} lojas com cadastro | ${r.com_offload || 0} calculadas | ${r.pendentes || 0} incompletas/inativas | ${Math.max(0,(r.lojas_no_cache||0)-(r.cadastradas_offload||0))} ainda sem cadastro central. Não recalcula rotas.`;
                this.renderRegrasOffload();
            } catch(e) {
                s.offloadAtivo = false;
                s.offloadTipos = [];
                s.offloadLojas = new Map();
                s.offloadErro = mensagemUsuario(e.message);
                if (resumo) resumo.textContent = `Offload indisponível: ${mensagemUsuario(e.message)}. O cadastro antigo de KM/tempo continua disponível.`;
            }
        },
        alternarRegrasOffload() {
            const painel = document.getElementById('offload-regras-painel');
            const btn = document.getElementById('offload-btn-regras');
            if (!painel) return;
            const abrir = painel.style.display === 'none';
            painel.style.display = abrir ? 'block' : 'none';
            if (btn) btn.setAttribute('aria-expanded', String(abrir));
            if (abrir) this.renderRegrasOffload();
        },
        renderRegrasOffload() {
            if (!s.offloadAtivo) {
                const body = document.getElementById('offload-regras-tbody');
                if (body) body.innerHTML = '<tr><td colspan="7">Cadastro de offload indisponível.</td></tr>';
                return;
            }
            const criarLinha = t => {
                let previsao = '—';
                try { previsao = formatoMinutosOffload(simularMinutosOffload(250,t).total); } catch(_) { /* regra incompleta */ }
                return `<tr><td>${esc(t.nome)}${t.ativo?'':' (inativo)'}</td>
                    <td>${esc(t.unidade || 'Não configurada')}</td><td>${esc(resumoRegraOffload(t))}</td>
                    <td>${t.minutos_fixos == null ? '—' : esc(t.minutos_fixos)}</td>
                    <td>${t.regra_versao == null ? '—' : esc(t.regra_versao)}</td><td>${esc(previsao)}</td>
                    <td class="admin-only">${this.session?.is_superadmin
                        ? `<button class="btn btn-secondary" ${t.ativo ? '' : 'disabled'} type="button" onclick="app.abrirRegraOffload(${Number(t.id)})">Editar regra</button>`
                        : '<span title="Apenas superadministrador">Somente superadmin</span>'}</td></tr>`;
            };
            if (typeof this._renderPagedRows === 'function') {
                this._renderPagedRows('offload-regras', 'offload-regras-tbody', s.offloadTipos, criarLinha, {colSpan:7, perPage:25, keepPage:true});
            } else {
                const body = document.getElementById('offload-regras-tbody');
                if (body) body.innerHTML = s.offloadTipos.slice(0,25).map(criarLinha).join('');
            }
        },
        abrirOffloadLoja(idx) {
            const r = s.dados[idx];
            if (!r || !s.offloadAtivo || this.session?.perfil_acesso !== 'admin') return;
            const cad = consultarLojaOffload(r.sigla_loja);
            document.getElementById('form-offload-loja').reset();
            document.getElementById('offload-loja-identificacao').textContent = `Loja ${r.sigla_loja} — CD ${this.session.sigla_cd}`;
            document.getElementById('offload-loja-sigla').value = r.sigla_loja;
            document.getElementById('offload-loja-versao').value = cad?.versao_registro ?? 0;
            const select = document.getElementById('offload-loja-tipo');
            select.innerHTML = '<option value="">— Selecione o tipo —</option>' + s.offloadTipos.map(t =>
                `<option value="${t.id}" ${t.ativo ? '' : 'disabled'}>${esc(t.nome)}${t.ativo ? '' : ' (inativo)'}</option>`).join('');
            select.value = cad?.tipo_loja_id == null ? '' : String(cad.tipo_loja_id);
            document.getElementById('offload-loja-caixas').value = cad?.caixas_previstas ?? '';
            document.getElementById('offload-loja-situacao').value = cad?.situacao_cadastro || 'Ativa';
            document.getElementById('offload-loja-observacao').value = cad?.observacao || '';
            this.simularOffloadLoja();
            this.openDrawer('modal-offload-loja');
        },
        simularOffloadLoja() {
            const el = document.getElementById('offload-loja-simulacao');
            if (!el) return;
            const tipoId = valor('offload-loja-tipo');
            const bruto = valor('offload-loja-caixas');
            if (!tipoId || bruto === '') {
                el.textContent = 'Informe tipo e caixas previstas. Se não houver dados, marque a situação como Pendente.';
                return;
            }
            const tipo = obterTipoOffload(tipoId);
            try {
                const caixas = Number(bruto);
                const calc = simularMinutosOffload(caixas, tipo);
                el.textContent = `${caixas.toLocaleString('pt-BR')} caixas • ${resumoRegraOffload(tipo)} • ${calc.variavel} min variáveis + ${calc.fixos} min fixos = ${calc.total} min de offload previsto. ${valor('offload-loja-situacao') === 'Ativa' ? '' : 'O cadastro não está ativo.'}`;
            } catch (e) { el.textContent = `Cálculo pendente: ${mensagemUsuario(e.message)}`; }
        },
        async salvarOffloadLoja(event) {
            event.preventDefault();
            if (this.session?.perfil_acesso !== 'admin') return;
            const tipoId = valor('offload-loja-tipo'), caixas = valor('offload-loja-caixas');
            const input = {
                sigla_loja: valor('offload-loja-sigla'),
                versao_registro: Number(valor('offload-loja-versao')),
                tipo_loja_id: tipoId === '' ? null : Number(tipoId),
                caixas_previstas: caixas === '' ? null : Number(caixas),
                situacao_cadastro: valor('offload-loja-situacao'),
                observacao: valor('offload-loja-observacao')
            };
            if (!confirm(`Salvar tipo/caixas da loja ${input.sigla_loja} para todas as rotas do CD ${this.session.sigla_cd}?
Nenhuma duração de rota ou escala será alterada.`)) return;
            try {
                const result = await apiOffload('salvar_loja', input);
                this.showToast(result.msg || 'Cadastro de offload atualizado.', 'success');
                this.fecharDrawer('modal-offload-loja');
                await this.carregarLojas();
            } catch(e) { this.showToast(e.message, 'error'); }
        },
        abrirRegraOffload(tipoId) {
            if (this.session?.perfil_acesso !== 'admin' || !this.session?.is_superadmin) return;
            const t = obterTipoOffload(tipoId);
            if (!t || !t.ativo) return;
            document.getElementById('form-offload-regra').reset();
            document.getElementById('offload-regra-titulo').textContent = `Regra de descarga — ${t.nome}`;
            document.getElementById('offload-regra-tipo-id').value = t.id;
            document.getElementById('offload-regra-id-atual').value = t.regra_id ?? 0;
            document.getElementById('offload-regra-unidade').value = t.unidade || 'undefined';
            document.getElementById('offload-regra-caixas-hora').value = t.caixas_por_hora ?? '';
            document.getElementById('offload-regra-tempo-caixa').value = t.tempo_por_caixa ?? '';
            document.getElementById('offload-regra-fixos').value = t.minutos_fixos ?? 0;
            this.atualizarCamposRegraOffload();
            this.openDrawer('modal-offload-regra');
        },
        atualizarCamposRegraOffload() {
            const u = valor('offload-regra-unidade');
            document.getElementById('offload-regra-grupo-hora').style.display = u === 'boxes_per_hour' ? 'block' : 'none';
            document.getElementById('offload-regra-grupo-tempo').style.display = (u === 'seconds_per_box' || u === 'minutes_per_box') ? 'block' : 'none';
            this.simularRegraOffload();
        },
        simularRegraOffload() {
            const el = document.getElementById('offload-regra-simulacao');
            if (!el) return;
            const t = {ativo:true, regra_id:1, unidade:valor('offload-regra-unidade'),
                caixas_por_hora: valor('offload-regra-caixas-hora'),
                tempo_por_caixa: valor('offload-regra-tempo-caixa'),
                minutos_fixos: Number(valor('offload-regra-fixos'))};
            try {
                el.textContent = [100,200,250,350].map(c=>`${c} caixas: ${formatoMinutosOffload(simularMinutosOffload(c,t).total)}`).join('  |  ');
            } catch(e) { el.textContent = `Simulação indisponível: ${mensagemUsuario(e.message)}`; }
        },
        async salvarRegraOffload(event) {
            event.preventDefault();
            if (this.session?.perfil_acesso !== 'admin' || !this.session?.is_superadmin) return;
            const unidade = valor('offload-regra-unidade');
            const input = {
                tipo_loja_id: Number(valor('offload-regra-tipo-id')),
                regra_id_atual: Number(valor('offload-regra-id-atual')),
                unidade, minutos_fixos: Number(valor('offload-regra-fixos')),
                caixas_por_hora: unidade === 'boxes_per_hour' ? Number(valor('offload-regra-caixas-hora')) : null,
                tempo_por_caixa: ['seconds_per_box','minutes_per_box'].includes(unidade) ? Number(valor('offload-regra-tempo-caixa')) : null
            };
            if (!confirm('Atenção: esta regra vale para TODOS os CDs. Criar nova versão? As previsões de offload deste tipo serão atualizadas, mas rotas/escalas existentes não serão alteradas.')) return;
            try {
                const result = await apiOffload('salvar_regra', input);
                this.showToast(result.msg || 'Regra atualizada.', 'success');
                this.fecharDrawer('modal-offload-regra');
                await this.carregarLojas();
            } catch(e) { this.showToast(e.message, 'error'); }
        },
        async carregarLojas() {
            const caixa = document.getElementById('lojas-resumo');
            if (!caixa && !document.getElementById('offload-cadastro-resumo')) return;
            const seq = ++s.lojasSeq;
            this._setViewStatus?.('view-lojas', 'Carregando cadastro e vínculos das lojas...', 'loading');
            this._setViewStatus?.('view-lojas-offload', 'Carregando regras e tipos de offload...', 'loading');
            if (caixa) caixa.textContent = 'Consultando cadastro interno...';
            try {
                const data = await api('listar');
                if (seq !== s.lojasSeq) return;
                s.dados = data.dados || [];
                await this.carregarDadosOffload();
                if (seq !== s.lojasSeq) return;
                const c = data.resumo;
                if (caixa) caixa.textContent = `${c.lojas} lojas distintas | ${c.registros} vínculos rota/loja | ${c.completos} completos | ${c.pendentes} incompletos | ${c.divergentes} lojas com valores divergentes`;
                this.filtrarLojas();
                this._setViewStatus?.('view-lojas', `${s.dados.length} vínculos carregados. Exibição de 25 registros por página.`, 'ready');
                this._setViewStatus?.('view-lojas-offload', s.offloadAtivo
                    ? `${s.offloadTipos.length} tipos de loja carregados. ${s.offloadLojas.size} cadastros de offload disponíveis.`
                    : `Cadastro de offload indisponível: ${s.offloadErro || 'erro não informado'}.`, s.offloadAtivo ? 'ready' : 'error');
            } catch (e) {
                if (seq !== s.lojasSeq) return;
                if (caixa) caixa.textContent = `Falha: ${mensagemUsuario(e.message)}`;
                this._setViewStatus?.('view-lojas', `Falha ao carregar lojas: ${mensagemUsuario(e.message)}`, 'error');
                this._setViewStatus?.('view-lojas-offload', `Falha ao carregar offload: ${mensagemUsuario(e.message)}`, 'error');
                this.showToast(e.message, 'error');
            }
        },
        filtrarLojas() {
            const q = valor('lojas-busca').toUpperCase();
            const status = valor('lojas-filtro');
            s.filtrados = s.dados.filter(r => {
                const cad = consultarLojaOffload(r.sigla_loja);
                const atende = !q || `${r.id_rota} ${r.sigla_loja} ${r.endereco || ''} ${cad?.tipo_loja_nome || ''}`.toUpperCase().includes(q);
                const filtro = !status || (status === 'pendente' && !r.completo) || (status === 'divergente' && r.divergente)
                    || (status === 'sem_rota' && r.sem_rota)
                    || (status === 'offload_pendente' && s.offloadAtivo && cad?.offload_minutos == null)
                    || (status === 'offload_ativo' && s.offloadAtivo && cad?.offload_minutos != null);
                return atende && filtro;
            });
            s.pagina = 0;
            this.renderLojas();
        },
        mudarPaginaLojas(delta) {
            const max = Math.max(0, Math.ceil(s.filtrados.length / lim) - 1);
            s.pagina = Math.min(max,Math.max(0,s.pagina + delta));
            this.renderLojas();
        },
        renderLojas() {
            const body = document.getElementById('lojas-tbody');
            if (!body) return;
            const inicio = s.pagina * lim;
            const rows = s.filtrados.slice(inicio, inicio + lim);
            body.innerHTML = rows.length ? rows.map(r => {
                const idx = s.dados.indexOf(r);
                const info = r.sem_rota ? 'Rota não encontrada' : r.localizacao_divergente ? 'Endereço/coordenadas divergentes' : !r.completo ? 'KM/tempo pendentes' : r.divergente ? 'Valores diferentes em outras rotas' : 'Completo';
                const cad = consultarLojaOffload(r.sigla_loja);
                const descricao = !s.offloadAtivo ? 'Indisponível' : cad?.offload_minutos != null
                    ? formatoMinutosOffload(cad.offload_minutos) : cad?.situacao_cadastro === 'Inativa' ? 'Inativa' : 'Pendente';
                const tiponome = !s.offloadAtivo ? '—' : (cad?.tipo_loja_nome || 'Não definido');
                const caixas = cad?.caixas_previstas == null ? '—' : Number(cad.caixas_previstas).toLocaleString('pt-BR');
                return `<tr><td><strong>${esc(r.sigla_loja)}</strong></td><td>${esc(r.id_rota)}</td>
                    <td style="max-width:300px;white-space:normal">${esc(r.endereco || '—')}</td>
                    <td>${r.distancia_km === null ? '—' : esc(Number(r.distancia_km).toLocaleString('pt-BR',{minimumFractionDigits:2,maximumFractionDigits:2}))}</td>
                    <td>${r.tempo_minutos === null ? '—' : esc(r.tempo_minutos) + ' min'}</td>
                    <td>${esc(r.dia_semana || '—')}</td><td>${esc(tiponome)}</td><td>${esc(caixas)}</td>
                    <td title="${esc(cad?.offload_motivo || '')}">${esc(descricao)}</td><td>${esc(info)}</td>
                    <td class="admin-only" style="white-space:nowrap"><button class="btn btn-secondary" type="button" ${r.sem_rota ? 'disabled title="Rota ausente no CD"' : ''} onclick="app.abrirCadastroLoja(${idx})">KM/tempo</button>
                    ${this._canOpenView?.('view-lojas-offload') ? `<button class="btn btn-secondary" type="button"
                    ${s.offloadAtivo ? '' : 'disabled title="Cadastro de offload indisponível"'} onclick="app.abrirOffloadLoja(${idx})">Offload</button>` : ''}</td></tr>`;
            }).join('') : `<tr><td colspan="11">Nenhuma loja para este filtro.</td></tr>`;
            const info = document.getElementById('lojas-paginacao');
            if (info) info.textContent = `${s.filtrados.length ? inicio + 1 : 0}–${Math.min(inicio+lim,s.filtrados.length)} de ${s.filtrados.length} registros • página ${s.pagina + 1} de ${Math.max(1,Math.ceil(s.filtrados.length/lim))}`;
            const previous = document.getElementById('lojas-pagina-anterior');
            const next = document.getElementById('lojas-pagina-proxima');
            if (previous) previous.disabled = s.pagina === 0;
            if (next) next.disabled = inicio + lim >= s.filtrados.length;
        },
        async abrirReferenciasV9820() {
            const dlg=document.getElementById('modal-referencias-v9820');
            try {
                const d=await api('referencias_v9820'),q=s=>dlg.querySelector(s),form=dlg.querySelector('form');
                const origem=q('[data-ref-origem]'),destino=q('[data-ref-destino]'),tipo=q('[data-ref-tipo]'),km=q('[data-ref-km]'),min=q('[data-ref-min]'),ev=q('[data-ref-evidencia]'),conf=q('[data-ref-confirmar]'),msg=q('[data-ref-msg]'),lista=q('[data-ref-lista]');
                form.reset();msg.textContent='';lista.replaceChildren();
                const preencher=(el,items)=>{el.replaceChildren();for(const [v,label,disabled] of items){const op=document.createElement('option');op.value=v;op.textContent=label;op.disabled=!!disabled;el.append(op);}};
                const pontos=Object.entries(d.pontos).map(([k,p])=>[k,`${k==='CD'?'Centro de Distribuição':k.slice(2)}${p?'':' · ponto pendente/divergente'}`,!p]);
                preencher(origem,[['','Selecione',false],...pontos]);preencher(destino,[['','Selecione',false],...pontos]);preencher(tipo,[['','Selecione',false],...Object.entries(d.tipos)]);
                let atual=null;
                const mostrar=()=>{atual=d.trechos.find(x=>x.vigente&&x.origem===origem.value&&x.destino===destino.value&&String(x.id_tipo_veiculo)===tipo.value)||null;km.value=atual?.distancia_km??'';min.value=atual?.tempo_minutos??'';ev.value=atual?.evidencia??'';conf.checked=false;const a=d.pontos[origem.value],b=d.pontos[destino.value];q('[data-ref-pontos]').textContent=a&&b?`${a.endereco} (${a.lat}, ${a.lng}) → ${b.endereco} (${b.lat}, ${b.lng})`:'';};
                origem.onchange=destino.onchange=tipo.onchange=mostrar;mostrar();
                for(const r of d.trechos){const p=document.createElement('p');p.textContent=`${r.origem} → ${r.destino} · ${r.perfil} · ${r.distancia_km} km / ${r.tempo_minutos} min · ${r.vigente?'Vigente':'Desatualizado: ponto/perfil mudou'}`;lista.append(p);}
                if(!d.trechos.length)lista.textContent='Nenhum trecho manual registrado.';
                form.onsubmit=async e=>{e.preventDefault();const btn=form.querySelector('button[type=submit]');if(btn.disabled)return;btn.disabled=true;try{const a=d.pontos[origem.value],b=d.pontos[destino.value];if(!a||!b||origem.value===destino.value)throw new Error('Selecione dois pontos distintos e válidos.');if(atual&&!confirm('Substituir explicitamente a referência manual já cadastrada?'))return;const r=await api('salvar_referencia_v9820',{origem:origem.value,destino:destino.value,id_tipo_veiculo:tipo.value,perfil:d.tipos[tipo.value],hash_origem:a.hash,hash_destino:b.hash,distancia_km:km.value,tempo_minutos:min.value,evidencia:ev.value,confirmar:conf.checked,token:atual?.token??''});this.showToast(r.msg);dlg.close();await this.abrirReferenciasV9820();}catch(e){msg.textContent=e.message;}finally{btn.disabled=false;}};
                if(!dlg.open)dlg.showModal();
            }catch(e){this.showToast(e.message,'error');}
        },
        abrirCadastroLoja(idx) {
            const row = (typeof idx === 'number' && idx >= 0) ? s.dados[idx] : null;
            s.editando = row;
            document.getElementById('loja-titulo').textContent = row ? `Editar ${row.sigla_loja} / ${row.id_rota}` : 'Nova loja na rota';
            document.getElementById('form-loja').reset();
            document.getElementById('loja-rota').value = row?.id_rota || '';
            document.getElementById('loja-sigla').value = row?.sigla_loja || '';
            document.getElementById('loja-endereco').value = row?.endereco || '';
            document.getElementById('loja-km').value = row?.distancia_km ?? '';
            document.getElementById('loja-minutos').value = row?.tempo_minutos ?? '';
            const lat=document.getElementById('loja-lat'),lng=document.getElementById('loja-lng');lat.value=row?.lat??'';lng.value=row?.lng??'';
            const limpar=()=>{document.getElementById('loja-confirmar-localizacao').checked=false;document.getElementById('loja-confirmar-metricas').checked=false;document.getElementById('loja-km').value='';document.getElementById('loja-minutos').value='';};
            document.getElementById('loja-endereco').oninput=()=>{lat.value='';lng.value='';limpar();};lat.oninput=lng.oninput=limpar;
            document.getElementById('loja-rota').readOnly = !!row;
            document.getElementById('loja-sigla').readOnly = !!row;
            this.openDrawer('modal-loja');
        },
        async salvarCadastroLoja(event) {
            event.preventDefault();
            const row = { id_rota: valor('loja-rota'), sigla_loja: valor('loja-sigla'),
                endereco: valor('loja-endereco'), distancia_km: valor('loja-km'), tempo_minutos: valor('loja-minutos'),
                lat:valor('loja-lat'),lng:valor('loja-lng'),confirmar_localizacao:document.getElementById('loja-confirmar-localizacao').checked,confirmar_novas_metricas:document.getElementById('loja-confirmar-metricas').checked };
            if(!s.editando&&!row.lat&&!row.lng){delete row.lat;delete row.lng;}
            if (s.editando) row.expected_snapshot = s.editando.snapshot;
            await this._executarLojas([row], true, true);
        },
        downloadModeloLojas() {
            const wb = XLSX.utils.book_new();
            const ws = XLSX.utils.aoa_to_sheet([
                ['ID_Rota','Sigla_Loja','Endereco','Distancia_KM','Tempo_Minutos']
            ]);
            ws['!cols'] = [{wch:16},{wch:16},{wch:50},{wch:20},{wch:20}];
            XLSX.utils.book_append_sheet(wb,ws,'Cadastro de Lojas');
            XLSX.writeFile(wb,'MBEscala_Modelo_Cadastro_Lojas.xlsx');
        },
        // TASK 007: importa SOMENTE a coluna CXS do Excel para caixas_previstas.
        // A previsao de offload e derivada dinamicamente: CXS + regra do tipo vigente.
        async importarCxsLojas(event) {
            const file = event.target.files[0]; event.target.value = '';
            if (!file) return;
            if (!/\.xlsx?$/i.test(file.name)) {
                this.showToast('Utilize uma planilha .xlsx ou .xls.', 'error'); return;
            }
            try {
                if (!s.offloadAtivo) throw new Error('Cadastro de offload indisponivel. Recarregue a pagina.');
                const wb = XLSX.read(new Uint8Array(await file.arrayBuffer()), {type:'array',raw:false});
                const abaPreferida = wb.SheetNames.find(n=>/cadastro de lojas|cadastro de rotas/i.test(n));
                const nomes = [abaPreferida, ...wb.SheetNames].filter((n,i,a)=>n && a.indexOf(n)===i);
                let dados = null, nomeAba = null;
                for (const nome of nomes) {
                    const matriz = XLSX.utils.sheet_to_json(wb.Sheets[nome], {header:1,raw:false,defval:''});
                    const cabe = matriz.slice(0,15).findIndex(row => {
                        const h = (row||[]).map(coluna);
                        return h.includes('cxs') && h.some(x => ['siglaloja','codigoloja','codloja','loja','restaurante'].includes(x));
                    });
                    if (cabe < 0) continue;
                    const indices = (matriz[cabe]||[]).map(coluna);
                    const iLoja = indices.findIndex(x=>['siglaloja','codigoloja','codloja','loja','restaurante'].includes(x));
                    const iCxs = indices.indexOf('cxs');
                    const iCd = indices.findIndex(x=>['siglacd','cd','centrodedistribuicao'].includes(x));
                    const porLoja = new Map();
                    for (let i=cabe+1; i<matriz.length; i++) {
                        const row = matriz[i] || [];
                        const loja = String(row[iLoja] ?? '').trim().toUpperCase();
                        if (!loja) continue;
                        const cd = iCd>=0 ? String(row[iCd] ?? '').trim().toUpperCase() : '';
                        const cdSessao = String(this.session.sigla_cd).toUpperCase();
                        if (cd && cd!==cdSessao && `CD${cd}`!==cdSessao) continue;
                        if (!/^[A-Z0-9][A-Z0-9_-]{0,49}$/.test(loja)) throw new Error(`Loja invalida na linha ${i+1}.`);
                        const bruto = String(row[iCxs] ?? '').trim();
                        if (bruto==='') continue; // Nao apagar CXS anterior por ausencia na planilha.
                        // Apenas inteiros; pontuacao de milhar e aceita, fracao e recusada.
                        const limpo = /^\d{1,3}(?:\.\d{3})+$/.test(bruto) ? bruto.replace(/\./g,'') : bruto;
                        if (!/^(?:0|[1-9]\d{0,6})$/.test(limpo) || Number(limpo)>1000000) {
                            throw new Error(`CXS invalido para ${loja} (linha ${i+1}).`);
                        }
                        const valor = Number(limpo);
                        if (porLoja.has(loja) && porLoja.get(loja)!==valor) {
                            throw new Error(`CXS conflitantes para a loja ${loja}. Corrija a planilha antes da importacao.`);
                        }
                        porLoja.set(loja,valor);
                    }
                    if (!porLoja.size) throw new Error(`A aba ${nome} tem CXS, mas nenhuma loja valida do CD selecionado.`);
                    dados = [...porLoja.entries()].map(([sigla_loja,cxs])=>({sigla_loja,cxs}));
                    nomeAba = nome;
                    break;
                }
                if (!dados) throw new Error('Nao encontrei cabecalhos Loja e CXS na mesma aba. Nenhum dado foi alterado.');
                if (dados.length>2500) throw new Error('Maximo de 2500 lojas por importacao.');
                const previa = await apiOffload('previa_cxs',{linhas:dados});
                const r = previa.resumo || {};
                const mudancas = (previa.itens||[]).filter(x=>x.acao!=='inalterada');
                const exemplos = mudancas.slice(0,8).map(x=>`${x.sigla_loja}: ${x.cxs_anterior??'sem CXS'} → ${x.cxs_nova}`).join('\n');
                const texto = `Aba: ${nomeAba} / CD: ${this.session.sigla_cd}\n`+
                    `Lojas lidas: ${r.recebidas||0}\nNovas: ${r.novas||0} | Alteradas: ${r.alteradas||0} | Iguais: ${r.inalteradas||0}\n`+
                    `Sem tipo de loja: ${r.pendentes_tipo||0} (continuam pendentes)\n`+
                    (exemplos ? `\nExemplos de alteracao:\n${exemplos}\n`:'')+
                    '\nConfirmar alteracao SOMENTE de CXS? Distancias, tempos de viagem, rotas e escalas permanecem iguais.';
                if (!mudancas.length) { this.showToast('Todas as CXS ja estao atualizadas. Nenhuma gravacao.', 'success'); return; }
                if (!window.confirm(texto)) return;
                const resposta = await apiOffload('aplicar_cxs',{linhas:dados,token:previa.token});
                this.showToast(resposta.msg||'CXS atualizadas.', 'success');
                await this.carregarLojas();
            } catch(e) {
                this.showToast(`Importacao CXS cancelada: ${mensagemUsuario(e.message)}`, 'error');
            }
        },
        async importarExcelLojas(event) {
            const file = event.target.files[0]; event.target.value = '';
            if (!file) return;
            if (!/\.xlsx?$/i.test(file.name)) { this.showToast('Envie .xlsx ou .xls. Arquivos .xlsb não são aceitos.', 'error'); return; }
            try {
                const wb = XLSX.read(new Uint8Array(await file.arrayBuffer()), {type:'array', cellDates:false});
                const nome = wb.SheetNames.find(n => /cadastro de lojas/i.test(n))
                    || wb.SheetNames.find(n => /cadastro de rotas/i.test(n)) || wb.SheetNames[0];
                const linhas = XLSX.utils.sheet_to_json(wb.Sheets[nome], {header:1,raw:false,defval:''});
                const rows = mapearExcel(linhas, nome, String(this.session.sigla_cd).toUpperCase());
                s.importacao = {rows, nome};
                const preencher = rows.filter(r => r.distancia_km === '' || r.tempo_minutos === '').length;
                if (!confirm(`Planilha: ${nome}\n${rows.length} pares rota/loja encontrados.\n${preencher} linhas sem KM ou minutos na planilha (dados antigos serão preservados).\n\nConferir o impacto no banco?`)) return;
                await this._executarLojas(rows, false, false);
            } catch (e) { this.showToast(`Não foi possível ler: ${mensagemUsuario(e.message)}`, 'error'); }
        },
        async _executarLojas(rows, manual, fechar) {
            try {
                const isAdmin = this.session.perfil_acesso === 'admin';
                if (!isAdmin) throw new Error('Apenas administradores podem editar lojas.');
                let sobrescrever = !!manual;
                let prev = await api('previa', {linhas:rows, sobrescrever});
                const conflitos = prev.contagem.conflito || 0;
                if (conflitos) {
                    const afetados = prev.linhas.filter(x=>x.acao==='conflito').slice(0,15)
                        .map(x=>`• ${x.rota}/${x.loja}`).join('\n');
                    if (!confirm(`${conflitos} cadastros têm KM/tempo já preenchidos e diferentes.\n${afetados}\n\nDeseja permitir a substituição EXPLÍCITA desses valores?\nCancelar mantém o histórico e encerra esta importação.`)) return;
                    sobrescrever = true;
                    prev = await api('previa', {linhas:rows, sobrescrever});
                }
                if (prev.erros.length) {
                    const t = prev.erros.slice(0,12).map(x=>`Linha ${x.linha}: ${x.motivo}`).join('\n');
                    throw new Error(`${prev.erros.length} linhas inválidas. Nada será salvo.\n${t}`);
                }
                const c = prev.contagem;
                const substituicoes = prev.linhas.filter(x=>x.acao==='substituir').slice(0,12)
                    .map(x=>`${x.rota}/${x.loja}`).join(', ');
                const resposta = `Prévia — ${rows.length} vínculos de loja\n`+
                    `Inserir completos: ${c.inserir}\nInserir pendentes: ${c.pendente}\nPreencher vazios: ${c.preencher}\n`+
                    `SUBSTITUIR registros existentes: ${c.substituir}\n${substituicoes ? `Afetados: ${substituicoes}\n` : ''}Sem alteração: ${c.inalterado}\n\n`+
                    `${prev.linhas.filter(x=>x.localizacao_alterada).length} localização(ões) alterada(s): métricas antigas deixam de ser reutilizadas se não confirmadas novamente.\nNenhum dado de rota, dia da semana ou Gantt será recalculado nesta etapa.\nConfirmar gravação no CD ${this.session.sigla_cd}?`;
                if (!confirm(resposta)) return;
                const done = await api('aplicar',{linhas:rows,sobrescrever,token:prev.token});
                const c2=done.contagem;
                this.showToast(`Loja(s) salvas: ${c2.inserir+c2.pendente+c2.preencher+c2.substituir} registros.`, 'success');
                if (fechar) this.fecharDrawer('modal-loja');
                await this.carregarLojas();
            } catch (e) { this.showToast(e.message, 'error'); }
        },
        async conciliarOffloadExcel(event) {
            const file = event.target.files[0];
            event.target.value = '';
            if (!file) return;
            const caixa = document.getElementById('offload-conciliacao-resultado');
            const resumo = document.getElementById('offload-conciliacao-resumo');
            if (this.session?.perfil_acesso !== 'admin') {
                this.showToast('Apenas administradores podem fazer a conciliação de lojas.', 'error');
                return;
            }
            if (!/\.xlsx?$/i.test(file.name)) {
                this.showToast('Selecione um Excel .xlsx ou .xls.', 'error'); return;
            }
            s.conciliacao = null;
            s.conciliacaoRef = null;
            s.conciliacaoCodigos = [];
            caixa.style.display = 'block';
            resumo.textContent = 'Lendo referência local e consultando lojas do CD...';
            try {
                const wb = XLSX.read(new Uint8Array(await file.arrayBuffer()), { type:'array', cellDates:false });
                const nome = wb.SheetNames.find(n => coluna(n) === 'calculooffload');
                if (!nome) throw new Error('Aba Cálculo Offload não encontrada.');
                const matriz = XLSX.utils.sheet_to_json(wb.Sheets[nome], {header:1,raw:true,defval:''});
                const ref = lerReferenciaOffload(matriz);
                const dadosAtuais = await api('listar');
                const resultado = gerarConciliaOffload(ref, dadosAtuais.dados || []);
                s.conciliacao = resultado;
                s.conciliacaoRef = ref;
                s.conciliacaoCodigos = [...new Set((dadosAtuais.dados || []).map(r =>
                    String(r.sigla_loja || '').trim().toUpperCase()).filter(Boolean))].sort();
                const pendentes = resultado.rows.filter(r=>r.pendente).length;
                const taxas = resultado.produtividade.map(([tipo,taxa])=>`${tipo}: ${taxa} caixas/h`).join(' | ');
                resumo.textContent = `${resultado.rows.length} lojas distintas no CD • ${pendentes} com pendências • `+
                    `${resultado.totalAtual} códigos na lista atualizada • ${resultado.totalAntiga} na lista antiga • `+
                    `${resultado.lojasSemCache} códigos da lista atualizada fora do cache deste CD. `+
                    `Produtividades: ${taxas}. Nenhuma informação foi gravada no banco.`;
                document.getElementById('offload-conciliacao-filtro').value = 'pendencias';
                document.getElementById('offload-conciliacao-busca').value = '';
                this.filtrarConciliaOffload();
            } catch (e) {
                resumo.textContent = `Não foi possível conciliar: ${mensagemUsuario(e.message)}`;
                document.getElementById('offload-conciliacao-tbody').innerHTML = '';
                document.getElementById('offload-conciliacao-rodape').textContent = '';
                this.showToast(e.message, 'error');
            }
        },
        filtrarConciliaOffload() {
            const tbody = document.getElementById('offload-conciliacao-tbody');
            if (!tbody || !s.conciliacao) return;
            const filtro = valor('offload-conciliacao-filtro');
            const busca = valor('offload-conciliacao-busca').toUpperCase();
            const filtrados = s.conciliacao.rows.filter(r =>
                (filtro !== 'pendencias' || r.pendente) &&
                (!busca || `${r.codigo} ${r.atualizado} ${r.antigo} ${r.situacao}`.toUpperCase().includes(busca)));
            const criarLinha = r => `<tr>
                <td><strong>${esc(r.codigo)}</strong></td><td>${esc(r.atualizado || '—')}</td>
                <td>${esc(r.antigo || '—')}</td><td>${r.vinculos}</td><td>${esc(r.situacao)}</td></tr>`;
            if (typeof this._renderPagedRows === 'function') {
                this._renderPagedRows('offload-conciliacao', 'offload-conciliacao-tbody', filtrados, criarLinha,
                    {colSpan:5, perPage:25, empty:'Nenhuma loja neste filtro.'});
            } else {
                tbody.innerHTML = filtrados.slice(0,25).map(criarLinha).join('') || '<tr><td colspan="5">Nenhuma loja neste filtro.</td></tr>';
            }
            document.getElementById('offload-conciliacao-rodape').textContent =
                `${filtrados.length} lojas correspondem ao filtro. O CSV contém todas as lojas do CD, sem corte por página.`;
        },
        /**
         * TASK 010: importa somente tipos seguros da lista atualizada H:I.
         * A:B e usada como trava de conflito. Nenhum volume, KM, regra, rota
         * ou escala e enviado/alterado nesta rotina.
         */
        async aplicarTiposConfiaveisOffload() {
            if (this.session?.perfil_acesso !== 'admin') {
                this.showToast('Somente administradores podem classificar lojas.', 'error'); return;
            }
            if (!s.offloadAtivo || !s.conciliacaoRef || !s.conciliacaoCodigos.length) {
                this.showToast('Concilie primeiro o Excel de offload deste CD.', 'error'); return;
            }
            const ref = s.conciliacaoRef;
            const linhas = s.conciliacaoCodigos.map(codigo => {
                const atual = ref.atual.dados.get(codigo);
                const antigo = ref.antiga.dados.get(codigo);
                return {
                    sigla_loja: codigo,
                    tipo_atual: atual?.tipo || '',
                    tipo_antigo: antigo?.tipo || '',
                    tem_atual: Boolean(atual),
                    tem_antigo: Boolean(antigo),
                    conflito_excel: ref.atual.duplicados.has(codigo) || ref.antiga.duplicados.has(codigo) ||
                        Boolean(atual && !atual.tipo) || Boolean(antigo && !antigo.tipo)
                };
            });
            if (!linhas.length || linhas.length > 2500) {
                this.showToast('Quantidade de lojas fora do limite permitido.', 'error'); return;
            }
            const botao = document.getElementById('offload-btn-aplicar-tipos');
            if (botao) botao.disabled = true;
            try {
                const previa = await apiOffload('previa_tipos', {linhas});
                const r = previa.resumo || {};
                const exemplos = (previa.amostras || []).slice(0, 8).map(x =>
                    `${x.sigla_loja}: ${x.tipo} (${x.motivo})`).join('\n');
                const texto = `CD ${this.session.sigla_cd} — importacao segura de tipos\n` +
                    `Tipos a preencher: ${r.atribuidas || 0}\n`+
                    `Tipos existentes preservados: ${r.mantidas || 0}\n`+
                    `Nao classificados / conflitos: ${r.ignoradas || 0}\n`+
                    `Aguardando CXS: ${r.sem_cxs || 0}\n`+
                    `Cadastros pendentes que ficarao ativos com CXS: ${r.ativadas || 0}\n`+
                    (exemplos ? `\nExemplos:\n${exemplos}\n` : '') +
                    '\nNao altera distancia, tempo de deslocamento, duracao das rotas ou escalas.\n\nConfirmar?';
                if (!(r.atribuidas > 0)) {
                    this.showToast('Nenhum tipo novo seguro: cadastros existentes e conflitos foram preservados.', 'info');
                    return;
                }
                if (!window.confirm(texto)) return;
                const aplicado = await apiOffload('aplicar_tipos', {linhas, token: previa.token});
                this.showToast(aplicado.msg || 'Tipos importados.', 'success');
                s.conciliacao = null;
                s.conciliacaoRef = null;
                s.conciliacaoCodigos = [];
                const painel = document.getElementById('offload-conciliacao-resultado');
                if (painel) painel.style.display = 'none';
                await this.carregarLojas();
            } catch (e) {
                this.showToast(`Classificacao nao aplicada: ${mensagemUsuario(e.message)}`, 'error');
            } finally {
                if (botao) botao.disabled = false;
            }
        },
        baixarConciliaOffload() {
            if (!s.conciliacao) return;
            const cabecalho = ['Loja','Tipo atualizado H:I','Tipo antigo A:B','Vínculos no CD','Situação'];
            const linhas = [cabecalho, ...s.conciliacao.rows.map(r =>
                [r.codigo,r.atualizado,r.antigo,r.vinculos,r.situacao])];
            const csv = '\ufeff' + linhas.map(row=>row.map(csvSeguro).join(';')).join('\r\n');
            const url = URL.createObjectURL(new Blob([csv],{type:'text/csv;charset=utf-8;'}));
            const a = document.createElement('a');
            a.href = url; a.download = 'MBEscala_conciliacao_offload.csv';
            document.body.appendChild(a); a.click(); a.remove();
            URL.revokeObjectURL(url);
        },
        _mapearExcelLojas: mapearExcel
    });
})();
