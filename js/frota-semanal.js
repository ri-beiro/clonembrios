(() => {
    const mensagemUsuario = valor => {
        if (typeof app !== 'undefined' && typeof app.mensagemOperacional === 'function') return app.mensagemOperacional(valor);
        console.warn('[MBEscala] Mensagem de operação', valor);
        return 'Não foi possível concluir a operação. Confira os dados e tente novamente.';
    };
    const obter = (id) => document.getElementById(`frota-semanal-${id}`);
    const painel = obter('painel');
    if (!painel) return;

    const prever = obter('prever');
    const fechar = obter('fechar');
    const resultado = obter('resultado');
    const mensagem = obter('status');
    const navegacao = obter('paginacao');
    const progresso = obter('progresso');
    const refazer = obter('refazer');

    let contexto = null;
    let ocupada = false;
    let podeRetomar = false;
    const LIMITE_INICIAL = 5;
    const barra = obter('barra');
    let estado = null, tentativa = 0, gravou = false;
    const LIMITE_MAXIMO = 20;
    let limiteRetomada = LIMITE_INICIAL;
    function novoPedido() { return Array.from(crypto.getRandomValues(new Uint8Array(16)), n => n.toString(16).padStart(2,'0')).join(''); }
    function ajustarLimite(limite, ms) {
        if (ms > 9000) return Math.max(1, Math.floor(limite * 0.6));
        if (ms < 3500) return Math.min(LIMITE_MAXIMO, limite + 3);
        return limite;
    }
    const analisadas = new Map();
    const historico = obter('lotes');
    const dias = obter('dias');
    const acumuladas = obter('acumuladas');

    function log(texto) {
        const li = document.createElement('li');
        li.textContent = texto;
        historico.append(li);
        historico.scrollTop = historico.scrollHeight;
        return li;
    }
    function zerarConsulta() {
        estado = null; tentativa = 0; gravou = false; podeRetomar = false;
        analisadas.clear(); historico.replaceChildren(); dias.replaceChildren(); acumuladas.replaceChildren();
        barra.max = 1; barra.value = 0; obter('total').textContent = '';
    }
    function registrarLote(dados) {
        for (const p of dados.propostas) analisadas.set(p.id_escala, {...p, situacao:'Confirmada'});
        for (const p of dados.pendencias) analisadas.set(p.id_escala, {...p, situacao:'Pendente'});
        atualizarTotais();
    }
    function atualizarTotais() {
        const registros = [...analisadas.values()];
        const confirmadas = registros.filter(p => p.situacao === 'Confirmada').length;
        const propostas = registros.filter(p => p.situacao === 'Proposta').length;
        const pendentes = registros.filter(p => p.situacao === 'Pendente');
        const incertas = registros.filter(p => p.situacao === 'Incerta').length;
        const total = estado?.sem_veiculo;
        barra.max = Math.max(1, total ?? registros.length);
        barra.value = Math.min(barra.max, registros.length);
        obter('total').textContent = `${registros.length}/${total ?? 'total a conferir'} viagens analisadas nesta consulta · ${confirmadas} veículos atribuídos · ${propostas} em validação · ${pendentes.length} pendentes · ${incertas} com gravação a conferir. ${estado ? `${estado.alocadas} já alocadas no início.` : ''}`;
        acumuladas.replaceChildren(...pendentes.map(p => {
            const li = document.createElement('li');
            const motivos = Object.entries(p.motivos_candidatos || {}).map(([m,n]) => `${n} × ${m}`).join(' | ');
            li.textContent = `${app._formatDateBr(p.data_escala)} · ${viagem(p)} · ${p.motivo || 'Motivo não informado.'}${motivos ? ` · ${motivos}` : ''}`;
            return li;
        }));
        if (!estado) return;
        dias.replaceChildren(...Array.from({length:7}, (_,i) => {
            const dt = new Date(`${contexto.inicio}T12:00:00Z`); dt.setUTCDate(dt.getUTCDate()+i);
            const data = dt.toISOString().slice(0,10);
            const base = estado.dias.find(d => d.data === data);
            const itens = registros.filter(p => p.data_escala === data);
            const div = document.createElement('div');
            div.textContent = `${app._formatDateBr(data)} · ${itens.length}/${base?.sem_veiculo ?? 0} analisadas · ${itens.filter(p => p.situacao === 'Confirmada').length} veículos atribuídos`;
            return div;
        }));
    }
    function contextoValido(pedido) {
        return contexto === pedido && painel.open && app.session?.sigla_cd === pedido.cd
            && app.session?.perfil_acesso === 'admin'
            && (!window.APP_SESSION || window.APP_SESSION.sigla_cd === pedido.cd);
    }
    async function lerEstado(pedido) {
        const dados = await app._fetchJson(`${app.API_URL}/veiculo_alocacao/semanal_estado?inicio=${encodeURIComponent(pedido.inicio)}`, {cache:'no-store', signal:AbortSignal.timeout(15000)});
        if (dados.status !== 'sucesso' || dados.sigla_cd !== pedido.cd || dados.inicio !== pedido.inicio || dados.fim !== pedido.fim || !Array.isArray(dados.dias) || !Number.isInteger(dados.sem_veiculo) || !Number.isInteger(dados.alocadas)) throw new Error('Não foi possível conferir a semana.');
        return dados;
    }
    let limiteLote = LIMITE_INICIAL;

    function atualizarControles() {
        prever.disabled = !contexto || ocupada;
        fechar.disabled = ocupada;
        resultado.setAttribute('aria-busy', String(ocupada));
        refazer.hidden = !podeRetomar;
        refazer.disabled = ocupada;
        navegacao.hidden = !podeRetomar;
    }

    function limparResultado() {
        resultado.hidden = true;
        obter('propostas').replaceChildren();
        obter('pendencias').replaceChildren();
    }

    function aplicarVisibilidade(aberto) {
        if (aberto && !painel.open) painel.showModal();
        if (!aberto && painel.open) painel.close();
        prever.setAttribute('aria-expanded', String(aberto));
    }

    function fecharPainel() {
        limparResultado();
        zerarConsulta();
        progresso.textContent = '';
        mensagem.textContent = '';
        aplicarVisibilidade(false);
        atualizarControles();
    }

    function atualizarPeriodo(inicio, fim, cd) {
        if (contexto?.inicio === inicio && contexto.cd === cd) return;
        contexto = {inicio, fim, cd};
        limiteLote = limiteRetomada = LIMITE_INICIAL;
        obter('contexto').textContent = `${cd} · ${app._formatDateBr(inicio)} a ${app._formatDateBr(fim)} · Todas as viagens da semana`;
        fecharPainel();
    }

    function viagem(item) {
        return `${item.id_rota || 'Rota sem identificação'} · #${item.id_escala}`;
    }

    function renderizar(dados) {
        const propostas = dados.propostas.map((item) => {
            const linha = document.createElement('tr');
            for (const valor of [viagem(item), app._formatDateBr(item.data_escala), item.placa,
                item.inicio_ocupacao, item.fim_ocupacao]) {
                linha.insertCell().textContent = valor;
            }
            return linha;
        });
        const pendencias = dados.pendencias.map((item) => {
            const linha = document.createElement('li');
            const detalhes = Object.entries(item.motivos_candidatos || {}).map(([motivo, qtd]) => `${qtd} × ${motivo}`).join(' | ');
            linha.textContent = `${app._formatDateBr(item.data_escala)} · ${viagem(item)} · ${item.motivo}${Number.isInteger(item.habilitados) ? ` · Habilitados: ${item.habilitados}; candidatos disponíveis: ${item.candidatos}` : ''}${detalhes ? ` · ${detalhes}` : ''}`;
            return linha;
        });
        obter('propostas').replaceChildren(...propostas);
        obter('pendencias').replaceChildren(...pendencias);
        obter('tabela').hidden = propostas.length === 0;
        obter('detalhes').hidden = pendencias.length === 0;
        const resumo = dados.resumo;
        obter('resumo').textContent = [
            `Processadas neste lote (${resumo.processadas}) · Elegíveis (${resumo.propostas}) · Pendentes (${resumo.pendentes}):`,
            `inviáveis (${resumo.inviaveis}), indisponíveis (${resumo.indisponiveis}),`,
            `sem dados operacionais (${resumo.sem_dados}), aguardando recurso (${resumo.aguardando_recurso}).`,
            `Já alocadas antes deste lote (${resumo.alocadas_na_semana}).`,
            resumo.sem_vinculo_frota ? `Sem cadastro de compatibilidade (${resumo.sem_vinculo_frota}, incluídas nas inviáveis). Habilite as rotas no cadastro de veículos.` : '',
            'Compatibilidade física desconhecida. Faltam dados de capacidade, peso, volume, dimensões e acesso às lojas.',
        ].join(' ');
        const lote = dados.segmento;
        progresso.textContent = `Analisadas neste lote: ${lote.analisadas}. Sem veículo na semana: ${lote.sem_veiculo}. Antes deste lote: ${lote.anteriores}. Depois deste lote: ${lote.posteriores}.`;
        resultado.hidden = false;
    }

    async function enviar(acao, corpo) {
        return app._fetchJson(`${app.API_URL}/veiculo_alocacao/${acao}`, {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify(corpo),
            signal: AbortSignal.timeout(45000),
        });
    }

    function validarPrevia(dados, pedido, apos) {
        const seg = dados.segmento;
        if (dados.status !== 'sucesso' || dados.sigla_cd !== pedido.cd || dados.inicio !== pedido.inicio || dados.fim !== pedido.fim
            || !/^[a-f0-9]{64}$/.test(dados.token || '') || !Number.isInteger(seg?.analisadas)
            || seg.limite !== limiteLote || JSON.stringify(seg.apos) !== JSON.stringify(apos)
            || !Array.isArray(dados.propostas) || !Array.isArray(dados.pendencias)
            || dados.compatibilidade_fisica !== 'UNKNOWN' || dados.resumo?.processadas !== seg.analisadas
            || seg.analisadas !== dados.propostas.length + dados.pendencias.length || seg.analisadas > limiteLote
            || (seg.proximo && (seg.analisadas === 0 || JSON.stringify(seg.proximo) === JSON.stringify(apos)))) {
            throw new Error('Não foi possível conferir a prévia do lote.');
        }
        const ids = [...dados.propostas, ...dados.pendencias].map(p => p.id_escala);
        if (ids.some(id => !Number.isInteger(id) || id <= 0 || analisadas.has(id)) || new Set(ids).size !== ids.length) {
            throw new Error('A programação mudou durante a consulta.');
        }
    }

    function validarRecibo(dados, lote) {
        if (dados.status !== 'sucesso' || dados.compatibilidade_fisica !== 'UNKNOWN'
            || !Number.isInteger(dados.alocadas) || typeof dados.idempotente !== 'boolean'
            || dados.alocadas !== lote.propostas.length || !Array.isArray(dados.alocacoes)
            || dados.alocacoes.length !== lote.propostas.length) throw new Error('Gravação não comprovada.');
        const chave = p => JSON.stringify([p.id_escala, p.id_veiculo, p.data_escala, p.placa, p.inicio_ocupacao, p.fim_ocupacao]);
        if (dados.alocacoes.map(chave).sort().join('|') !== lote.propostas.map(chave).sort().join('|')) {
            throw new Error('Recibo divergente das atribuições do lote.');
        }
    }

    async function executar() {
        if (!contexto || ocupada) return;
        const pedido = contexto;
        const atualizar = gravou;
        zerarConsulta(); gravou = atualizar;
        limiteLote = limiteRetomada;
        refazer.textContent = 'Retomar processamento';
        limparResultado(); progresso.textContent = '';
        aplicarVisibilidade(true);
        ocupada = true;
        atualizarControles();
        let apos = null, cronometro = null, escritaIncerta = false;
        const inicioExecucao = Date.now();
        let analiseMs = 0, gravacaoMs = 0;
        try {
            if (!contextoValido(pedido)) throw new Error('CD ou perfil alterado.');
            mensagem.textContent = 'Conferindo a semana e a trava de planejamento…';
            estado = await lerEstado(pedido);
            if (!contextoValido(pedido)) return;
            atualizarTotais();
            if (estado.planejamento_ativo !== false) throw new Error('Trava ocupada ou não conferida. Nenhum lote iniciado.');
            // Uma passagem sequencial. Cada lote gravado fica visível ao cálculo seguinte.
            // Limite adicional protege de um cursor defeituoso ou de malha em alteração contínua.
            const maxTentativas = Math.max(3, estado.sem_veiculo * 3 + 3);
            while (true) {
                if (!contextoValido(pedido)) return;
                if (tentativa >= maxTentativas) throw new Error('Limite de segurança atingido. Confira a semana e retome.');
                const numero = ++tentativa;
                const inicioTempo = Date.now();
                const registro = log(`Lote ${numero} · até ${limiteLote} viagens · analisando e gravando…`);
                const atualizarTempo = () => { if (contextoValido(pedido)) mensagem.textContent = `Lote ${numero} · analisando e gravando · até ${limiteLote} viagens · ${Math.floor((Date.now()-inicioTempo)/1000)}s` ; };
                atualizarTempo(); cronometro = setInterval(atualizarTempo, 1000);
                const idPedido = novoPedido();
                // O lote inteiro é uma escrita; qualquer resposta perdida é incerta.
                // Nunca reduzir e reenviar automaticamente um pedido que pode ter sido gravado.
                escritaIncerta = true; gravou = true;
                const lote = await enviar('semanal_automatico', {inicio:pedido.inicio, segmentado:true, apos, limite:limiteLote, pedido:idPedido});
                if (!contextoValido(pedido)) return;
                validarPrevia(lote,pedido,apos);
                if (lote.pedido !== idPedido || !Number.isInteger(lote.metricas?.analise_ms) || lote.metricas.analise_ms < 0
                    || !Number.isInteger(lote.metricas?.gravacao_ms) || lote.metricas.gravacao_ms < 0) throw new Error('Resposta automática não conferida.');
                validarRecibo(lote.recibo,lote);
                escritaIncerta = false;
                analiseMs += lote.metricas.analise_ms; gravacaoMs += lote.metricas.gravacao_ms;
                renderizar(lote); registrarLote(lote);
                clearInterval(cronometro); cronometro = null;
                const ms = Date.now()-inicioTempo;
                registro.textContent = `Lote ${numero} · ${lote.segmento.analisadas} analisadas · ${lote.propostas.length} gravadas · ${lote.pendencias.length} pendências · ${(ms/1000).toFixed(1)}s (análise ${(lote.metricas.analise_ms/1000).toFixed(1)}s / gravação ${(lote.metricas.gravacao_ms/1000).toFixed(1)}s)`;
                limiteLote = ajustarLimite(limiteLote, ms);
                limiteRetomada = limiteLote;
                if (!lote.segmento.proximo) break;
                apos = lote.segmento.proximo;
            }
            mensagem.textContent = 'Conferindo o resultado gravado da semana…';
            const final = await lerEstado(pedido);
            if (!contextoValido(pedido)) return;
            const confirmadas = [...analisadas.values()].filter(p => p.situacao === 'Confirmada').length;
            const registrosPendentes = [...analisadas.values()].filter(p => p.situacao === 'Pendente');
            const pendentes = registrosPendentes.length;
            const categorias = ['INVIAVEL','INDISPONIVEL','SEM_DADOS','AGUARDANDO_RECURSO'].map((c,i) => `${['inviáveis','indisponíveis','sem dados operacionais','aguardando recurso'][i]}: ${registrosPendentes.filter(p => p.categoria === c).length}`).join(' · ');
            obter('resumo').textContent = `Consulta final do banco: ${final.alocadas} viagens com veículo e ${final.sem_veiculo} sem veículo. ${confirmadas} novas atribuições comprovadas nesta execução. Pendências analisadas: ${categorias}. Tempo total: ${((Date.now()-inicioExecucao)/1000).toFixed(1)}s; análise ${(analiseMs/1000).toFixed(1)}s; gravação ${(gravacaoMs/1000).toFixed(1)}s. Compatibilidade física desconhecida; capacidade, peso, volume, dimensões e acesso às lojas não validados.`;
            resultado.hidden = false;
            obter('tabela').hidden = true;
            obter('detalhes').hidden = true;
            if (final.planejamento_ativo !== false || analisadas.size !== estado.sem_veiculo || final.sem_veiculo !== pendentes || final.alocadas !== estado.alocadas + confirmadas) {
                mensagem.textContent = 'Passagem encerrada com divergência na contagem da semana. Confira a matriz antes de retomar.';
                podeRetomar = true;
            } else {
                mensagem.textContent = `Processamento concluído: ${confirmadas} novas atribuições gravadas, ${pendentes} pendências. Confira o relatório acumulado.`;
                limiteRetomada = LIMITE_INICIAL;
                if (pendentes && confirmadas) { podeRetomar = true; refazer.textContent = 'Reprocessar pendências'; }
            }
        } catch (erro) {
            if (contextoValido(pedido)) {
                if (escritaIncerta) {
                    limiteRetomada = Math.max(1, Math.floor(limiteLote / 2));
                    log(`Lote ${tentativa}: gravação não comprovada (${erro.httpStatus || erro.name || 'erro'}). Nenhum reenvio automático.`);
                    mensagem.textContent = 'Gravação deste lote não comprovada. As atribuições anteriores permanecem. Confira a matriz e a trava; Retomar processamento consulta o banco, preserva alocações existentes e usa lote menor.';
                } else {
                    mensagem.textContent = `Processamento interrompido. ${mensagemUsuario(erro.message)} As atribuições já gravadas permanecem.`;
                }
                podeRetomar = true;
            }
        } finally {
            if (cronometro !== null) clearInterval(cronometro);
            if (contexto === pedido && painel.open && !contextoValido(pedido)) {
                mensagem.textContent = 'CD ou perfil alterado. Processamento interrompido; confira a matriz antes de iniciar outra execução.';
            }
            ocupada = false;
            atualizarControles();
        }
    }

    prever.addEventListener('click', executar);
    // Retomada é uma nova passagem baseada no banco, nunca uma repetição cega de escrita.
    refazer.addEventListener('click', executar);
    function fecharConsulta() {
        if (ocupada) return;
        const atualizar = gravou;
        fecharPainel();
        if (atualizar) void app.carregarFrota();
        if (!prever.disabled) prever.focus();
    }
    fechar.addEventListener('click', fecharConsulta);
    painel.addEventListener('cancel', evento => { evento.preventDefault(); fecharConsulta(); });
    window.addEventListener('pageshow', (evento) => {
        if (evento.persisted) fecharPainel();
    });
    window.frotaSemanal = {atualizarPeriodo};
})();
