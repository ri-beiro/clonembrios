(() => {
    const mensagemUsuario = valor => {
        if (typeof app !== 'undefined' && typeof app.mensagemOperacional === 'function') return app.mensagemOperacional(valor);
        console.warn('[MBEscala] Mensagem de operação', valor);
        return 'Não foi possível concluir a operação. Confira os dados e tente novamente.';
    };
    const el = id => document.getElementById(id);
    const tela = el('view-planos');
    if (!tela) return;

    const textos = {
        versao_ja_publicada: 'Versão já publicada.',
        versao_base_alterada: 'A publicação de referência mudou.',
        referencia_passada: 'A referência começa antes da data atual.',
        dias_sem_padrao_publicado: 'Há datas sem um padrão semanal publicado.',
        cadastro_sem_rotas_ativas: 'O CD está sem rotas ativas cadastradas.',
        dia_com_publicacao_operacional: 'O dia já possui publicação operacional.',
        fontes_alteradas: 'As fontes mudaram após a captura. Crie um novo rascunho.',
        dia_semana_desconhecido: 'Dia da semana desconhecido',
        duracao_nao_informada: 'Duração não informada',
        horario_invalido: 'Horário inválido',
        paradas_nao_informadas: 'Paradas não informadas',
        DEMANDA_INCOMPLETA: 'Demanda incompleta',
        VINCULO_OPERACIONAL_EXISTENTE: 'Vínculo existente a revisar',
        COMPROMISSO_EXISTENTE: 'Compromisso preservado',
        COMPROMISSO_EM_FOLGA_NO_CENARIO: 'Compromisso preservado com conflito de folga no cenário',
        SEM_VEICULO_ELEGIVEL: 'Veículo elegível não disponível',
        SEM_MOTORISTA_ELEGIVEL: 'Motorista elegível não disponível',
        SEM_AJUDANTE_ELEGIVEL: 'Ajudante elegível não disponível',
        PERNOITE_EXIGE_REVISAO: 'Pernoite exige revisão',
        LIMITE_JORNADA_PLANEJADA: 'Excede limite de jornada planejada'
    };
    const politicas = {vigente:'Calendário vigente', '6x1_fixa':'6×1 fixa', '6x1_d06':'6×1 D06',
        '5x2_consecutiva':'5×2 consecutiva', '5x2_fixa_rotativa':'5×2 fixa + rotativa'};
    const state = {filtro: null, cursor: null, base: 0, detalhe: null, previa: null, pagina: 0, grupos: [], request: null};
    const esc = value => String(value ?? '—').replace(/[&<>"']/g, char => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    })[char]);
    const cd = () => window.APP_SESSION?.sigla_cd;
    const mensagem = texto => { el('planos-status').textContent = texto; };
    const filtro = () => {
        const tipo = el('planos-tipo').value;
        const valor = el('planos-referencia').value;
        return {tipo, referencia:tipo === 'periodico' && valor ? valor + '-01' : valor};
    };
    const fechou = () => {
        state.detalhe = state.previa = null;
        el('planos-detalhe').hidden = true;
        el('planos-previa').hidden = true;
        if (el('planos-publicar-form')) el('planos-publicar-form').hidden = true;
    };

    async function requisicao(acao, dados, post = false) {
        state.request?.abort();
        const controller = new AbortController();
        state.request = controller;
        const timeout = setTimeout(() => controller.abort('timeout'), 30000);
        try {
            const query = post ? '' : '?' + new URLSearchParams(dados);
            const opcoes = {signal: controller.signal};
            if (post) Object.assign(opcoes, {
                method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify(dados)
            });
            const response = await fetch('api/planos/' + acao + query, opcoes);
            const body = await response.json();
            if (state.request !== controller) return null;
            if (!response.ok || body.status !== 'sucesso') throw new Error(body.msg || 'Falha HTTP ' + response.status);
            if (body.cd !== cd()) throw new Error('O CD mudou. Atualize a consulta.');
            return body;
        } catch (erro) {
            if (state.request !== controller) return null;
            console.warn('[MBEscala] Consulta de planos não concluída', erro);
            throw new Error(controller.signal.reason === 'timeout' ? 'A consulta demorou mais que o esperado. Tente novamente.' : mensagemUsuario(erro.message));
        } finally {
            clearTimeout(timeout);
        }
    }

    async function listar(antes = null, manter = false) {
        const criterios = filtro();
        const dados = {...criterios};
        if (antes) dados.antes = antes;
        if (!manter) fechou();
        mensagem('Consultando versões do recorte…');
        const body = await requisicao('listar', dados);
        if (!body) return;
        state.filtro = JSON.stringify(criterios);
        state.base = body.versao_publicada;
        state.cursor = body.cursor;
        el('planos-lista').innerHTML = body.planos.map(p => `<tr><td>${esc(p.versao)}</td>
            <td>${p.publicado_em ? 'Publicada' : 'Rascunho'}</td><td>${esc(p.motivo)}</td><td>${esc(p.criado_em)}</td>
            <td><button type="button" class="btn btn-secondary" data-plano="${esc(p.id)}">Abrir</button></td></tr>`).join('')
            || '<tr><td colspan="5">Nenhuma versão neste recorte.</td></tr>';
        el('planos-mais').hidden = !body.cursor;
        mensagem(`CD ${body.cd} · ${criterios.referencia}. ${body.versao_publicada ? 'Versão publicada ' + body.versao_publicada : 'Sem versão publicada'}.`);
    }

    function renderizarTabela() {
        const {titulos, linhas, celulas} = state.grupos;
        const pagina = state.pagina;
        const max = Math.max(1, Math.ceil(linhas.length / 20));
        el('planos-detalhe-head').innerHTML = `<tr>${titulos.map(t => '<th scope="col">' + esc(t) + '</th>').join('')}</tr>`;
        el('planos-detalhe-lista').innerHTML = linhas.slice(pagina * 20, pagina * 20 + 20).map(x =>
            `<tr>${celulas(x).map(c => '<td>' + c + '</td>').join('')}</tr>`).join('')
            || `<tr><td colspan="${titulos.length}">Nenhuma demanda no recorte.</td></tr>`;
        el('planos-detalhe-pagina').textContent = `Página ${pagina + 1} de ${max} · ${linhas.length} registros`;
        el('planos-detalhe-anterior').disabled = pagina === 0;
        el('planos-detalhe-proxima').disabled = pagina + 1 >= max;
    }

    function mostrar(plano) {
        fechou();
        state.detalhe = plano;
        state.pagina = 0;
        const snap = plano.snapshot;
        const rotas = plano.dia?.rotas ?? snap.dia?.rotas ?? snap.rotas;
        const dia = plano.dia ?? snap.dia;
        let contexto = plano.publicado_em ? 'Publicada.' : 'Rascunho.';
        if (snap.periodico) contexto += ` Origem periódica v${snap.periodico.versao}.`;
        if (dia?.semanal) contexto += ` Padrão semanal v${dia.semanal.versao} de ${dia.semanal.referencia}.`;
        if (plano.dia) contexto += ` Recorte de ${plano.dia.data}.`;
        if (snap.publicacao_operacional) contexto += ` Já existe publicação operacional v${snap.publicacao_operacional.versao}.`;
        if (snap.dias_sem_padrao) contexto += ` ${snap.dias_sem_padrao} dias sem padrão publicado.`;
        const ehFolgas = plano.tipo === 'folgas';
        if (ehFolgas) {
            contexto = `${plano.publicado_em ? 'Cenário publicado' : 'Rascunho de cenário'}. Origem diária #${snap.diario.id}, `
                + `periódica #${snap.periodico.id} e semanal #${snap.semanal.id}. Hash da demanda ${snap.hash_demanda}. `
                + 'As propostas não são alocações. Repouso executado, feriados contratuais e capacidade de carga aguardam homologação.';
        }
        el('planos-titulo-detalhe').textContent = `Versão ${plano.versao} · ${plano.referencia}`;
        el('planos-descricao-detalhe').textContent = contexto;
        const label = el('planos-aceite-descricao');
        if (label) label.textContent = ehFolgas ? 'Aprovo o cenário de folgas para planejamento.'
            : 'Aprovo a versão de demanda exibida.';
        el('planos-previa-btn').hidden = Boolean(plano.publicado_em || plano.dia);
        if (ehFolgas) {
            state.grupos = {
                titulos: ['Política', 'Rotas', 'Propostas', 'Preservadas', 'Pendentes', 'Folgas', 'Saldo de reserva', 'Detalhes'],
                linhas: Object.entries(snap.cenarios),
                celulas: ([nome, c]) => [esc(politicas[nome]), esc(c.resumo.demanda), esc(c.resumo.propostas),
                    esc(c.resumo.preservadas), esc(c.resumo.pendentes), esc(c.resumo.folgas_planejadas),
                    esc(c.resumo.saldo_indicativo_reserva),
                    `<button type="button" class="btn btn-secondary" data-cenario="${esc(nome)}">Ver viagens</button>`]
            };
        } else if (rotas) {
            state.grupos = {
                titulos: ['Rota', 'Dia cadastrado', 'Saída original', 'Duração planejada (h)', 'Grupo', 'Pendências'],
                linhas: rotas,
                celulas: r => [esc(r.id), esc(r.dia_semana), esc(r.horario_saida),
                    Number(r.duracao_estimada_hs) > 0 ? esc(r.duracao_estimada_hs) : 'Não informada',
                    esc(r.grupo_exigido), esc((r.pendencias || []).map(p => textos[p] || p).join('; ') || '—')]
            };
        } else {
            state.grupos = {
                titulos: ['Data', 'Padrão semanal', 'Rotas', 'Rotas com pendências', 'Folgas planejadas', 'Ausências integrais', 'Sem bloqueio civil'],
                linhas: snap.dias,
                celulas: d => [d.semanal ?
                    `<button type="button" class="btn btn-secondary" data-dia="${esc(d.data)}">${esc(d.data)}</button>` : esc(d.data),
                    esc(d.semanal?.versao), esc(d.demanda?.rotas), esc(d.demanda?.pendentes),
                    esc(d.quadro_civil.folga_planejada), esc(d.quadro_civil.ausencia_integral), esc(d.quadro_civil.sem_bloqueio_civil)]
            };
        }
        renderizarTabela();
        el('planos-detalhe').hidden = false;
    }

    function viagensDoCenario(nome) {
        const plano = state.detalhe;
        const cenario = plano.snapshot.cenarios[nome];
        if (!cenario) return;
        const faixas = Object.entries(cenario.por_grupo_horario).flatMap(([grupo, horarios]) =>
            Object.entries(horarios).map(([faixa, valores]) => ({grupo, faixa, ...valores})));
        state.pagina = 0;
        state.grupos = {
            titulos: ['Grupo', 'Hora', 'Viagem', 'Demanda', 'Propostas', 'Preservadas', 'Pendentes', 'Resultado'],
            linhas: [...faixas, ...cenario.viagens],
            celulas: item => [esc(item.grupo), esc(item.faixa ?? item.hora), esc(item.id_rota),
                esc(item.demanda), esc(item.propostas), esc(item.preservadas), esc(item.pendentes),
                esc(item.id_rota ? (item.motivo ? textos[item.motivo] || item.motivo : 'Proposta') : 'Total do horário')]
        };
        const texto = document.createTextNode(`${politicas[nome]} · janela ${plano.referencia} `);
        const voltar = document.createElement('button');
        voltar.type = 'button';
        voltar.className = 'btn btn-secondary';
        voltar.textContent = 'Voltar à comparação';
        voltar.addEventListener('click', () => mostrar(plano));
        el('planos-descricao-detalhe').replaceChildren(texto, voltar);
        renderizarTabela();
    }

    async function abrir(id, dia = null) {
        const body = await requisicao('consultar', dia ? {id, dia} : {id});
        if (body) mostrar(body.plano);
    }

    async function previa() {
        const body = await requisicao('previa', {id:state.detalhe.id});
        if (!body) return;
        state.previa = body;
        const diff = body.diferencas;
        const info = Object.entries(diff).map(([k, valores]) => {
            const lista = valores.slice(0, 15).map(esc).join(', ');
            return `<li>${{incluidas:'Inclusões', removidas:'Remoções', alteradas:'Alterações'}[k]} (${valores.length}) ${lista}${valores.length > 15 ? ' …' : ''}</li>`;
        }).join('');
        const impedimentos = body.impedimentos.map(i => `<li>${esc(textos[i] || i)}</li>`).join('');
        el('planos-previa').innerHTML = `<h3>Diferenças em relação à base v${esc(body.versao_base)}</h3>
            <ul>${info}${impedimentos}</ul>`;
        el('planos-previa').hidden = false;
        if (el('planos-publicar-form')) {
            el('planos-publicar-form').hidden = !body.publicavel;
            el('planos-aceite').checked = false;
        }
    }

    async function rascunhar() {
        if (state.filtro !== JSON.stringify(filtro())) throw new Error('Consulte as versões deste recorte antes de criar o rascunho.');
        const body = await requisicao('rascunho', {...filtro(), versao_base:state.base, motivo:el('planos-motivo').value}, true);
        if (!body) return;
        await listar(null, true);
        mostrar(body.plano);
        mensagem(body.reexecutado ? 'Rascunho já registrado.' : 'Rascunho capturado a partir das fontes do CD.');
    }

    async function publicar() {
        const body = await requisicao('publicar', {
            id:state.detalhe.id, hash_previa:state.previa.hash_previa,
            motivo:el('planos-motivo-publicacao').value, aceite:el('planos-aceite').checked
        }, true);
        if (!body) return;
        await listar(null, true);
        mostrar(body.plano);
        mensagem(body.plano.tipo === 'folgas' ? 'Cenário de folgas publicado. Escalas operacionais preservadas.'
            : 'Versão de demanda publicada. Escalas operacionais preservadas.');
    }

    function executar(acao, botao = null) {
        if (botao) botao.disabled = true;
        Promise.resolve().then(acao).catch(erro => mensagem(mensagemUsuario(erro.message))).finally(() => {
            if (botao) botao.disabled = false;
        });
    }

    el('planos-tipo').addEventListener('change', () => {
        const campo = el('planos-referencia');
        campo.type = el('planos-tipo').value === 'periodico' ? 'month' : 'date';
        el('planos-rotulo-data').textContent = {
            semanal:'Segunda-feira de vigência', periodico:'Mês', diario:'Data do plano', folgas:'Dia da demanda publicada'
        }[el('planos-tipo').value];
        fechou();
    });
    el('planos-referencia').addEventListener('change', fechou);
    for (const [id, acao] of [['planos-filtro', listar], ['planos-rascunho-form', rascunhar], ['planos-publicar-form', publicar]]) {
        el(id)?.addEventListener('submit', event => {
            event.preventDefault();
            executar(acao, event.submitter);
        });
    }
    el('planos-lista').addEventListener('click', event => {
        const botao = event.target.closest('button[data-plano]');
        if (botao) executar(() => abrir(botao.dataset.plano), botao);
    });
    el('planos-detalhe-lista').addEventListener('click', event => {
        const cenario = event.target.closest('button[data-cenario]');
        if (cenario) viagensDoCenario(cenario.dataset.cenario);
        const botao = event.target.closest('button[data-dia]');
        if (botao) executar(() => abrir(state.detalhe.id, botao.dataset.dia), botao);
    });
    el('planos-previa-btn').addEventListener('click', event => executar(previa, event.currentTarget));
    el('planos-mais').addEventListener('click', event => executar(() => listar(state.cursor), event.currentTarget));
    el('planos-detalhe-anterior').addEventListener('click', () => {state.pagina--; renderizarTabela();});
    el('planos-detalhe-proxima').addEventListener('click', () => {state.pagina++; renderizarTabela();});
})();
