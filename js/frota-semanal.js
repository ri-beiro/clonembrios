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
    const formulario = obter('form');
    const motivo = obter('motivo');
    const confirmar = obter('confirmar');
    const navegacao = obter('paginacao');
    const progresso = obter('progresso');
    const avancar = obter('proximo');
    const reiniciar = obter('reiniciar');
    const refazer = obter('refazer');

    let contexto = null;
    let previa = null;
    let ocupada = false;
    let cursorAtual = null;
    let proximo = null;
    let reabrirLote = false;

    function motivoValido() {
        const tamanho = [...motivo.value.trim()].length;
        return tamanho >= 8 && tamanho <= 200;
    }

    function atualizarControles() {
        prever.disabled = !contexto || ocupada;
        confirmar.disabled = ocupada || !previa?.propostas.length || !motivoValido();
        motivo.disabled = ocupada;
        resultado.setAttribute('aria-busy', String(ocupada));
        avancar.hidden = !proximo;
        avancar.disabled = ocupada;
        avancar.textContent = previa?.propostas.length ? 'Avançar sem confirmar este lote' : 'Abrir próximo lote';
        reiniciar.hidden = !cursorAtual;
        reiniciar.disabled = ocupada;
        refazer.hidden = !reabrirLote;
        refazer.disabled = ocupada;
        navegacao.hidden = !cursorAtual && !proximo && !reabrirLote;
    }

    function limparPrevia() {
        previa = null;
        formulario.reset();
        formulario.hidden = true;
        resultado.hidden = true;
        obter('propostas').replaceChildren();
        obter('pendencias').replaceChildren();
    }

    function aplicarVisibilidade(aberto) {
        painel.hidden = !aberto;
        prever.setAttribute('aria-expanded', String(aberto));
    }

    function fecharPainel() {
        limparPrevia();
        cursorAtual = null;
        proximo = null;
        reabrirLote = false;
        progresso.textContent = '';
        mensagem.textContent = '';
        aplicarVisibilidade(false);
        atualizarControles();
    }

    function atualizarPeriodo(inicio, fim, cd) {
        if (contexto?.inicio === inicio && contexto.cd === cd) return;
        contexto = {inicio, fim, cd};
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
            `Processadas neste lote (${resumo.processadas}) · Propostas (${resumo.propostas}) · Pendentes (${resumo.pendentes}):`,
            `inviáveis (${resumo.inviaveis}), indisponíveis (${resumo.indisponiveis}),`,
            `sem dados operacionais (${resumo.sem_dados}), aguardando recurso (${resumo.aguardando_recurso}).`,
            `Já alocadas na semana (${resumo.alocadas_na_semana}).`,
            resumo.sem_vinculo_frota ? `Sem cadastro de compatibilidade (${resumo.sem_vinculo_frota}, incluídas nas inviáveis). Habilite as rotas no cadastro de veículos.` : '',
            'Compatibilidade física desconhecida. Faltam dados de capacidade, peso, volume, dimensões e acesso às lojas.',
        ].join(' ');
        const lote = dados.segmento;
        progresso.textContent = `Analisadas neste lote: ${lote.analisadas}. Sem veículo na semana: ${lote.sem_veiculo}. Antes deste lote: ${lote.anteriores}. Depois deste lote: ${lote.posteriores}.`;
        formulario.hidden = propostas.length === 0;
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

    async function abrirLote(apos) {
        if (!contexto || ocupada) return;
        const pedido = contexto;
        limparPrevia();
        cursorAtual = apos;
        proximo = null;
        reabrirLote = false;
        progresso.textContent = '';
        aplicarVisibilidade(true);
        mensagem.textContent = 'Calculando a prévia de atribuição…';
        ocupada = true;
        atualizarControles();
        try {
            const dados = await enviar('semanal_previa', {inicio: pedido.inicio, segmentado: true, apos});
            if (contexto !== pedido || painel.hidden) return;
            if (dados.sigla_cd !== pedido.cd || dados.inicio !== pedido.inicio || dados.fim !== pedido.fim
                || typeof dados.token !== 'string' || !Number.isInteger(dados.segmento?.analisadas)
                || !Array.isArray(dados.propostas) || !Array.isArray(dados.pendencias)
                || dados.compatibilidade_fisica !== 'UNKNOWN' || !Number.isInteger(dados.resumo?.processadas)) {
                throw new Error('Não foi possível conferir a prévia.');
            }
            renderizar(dados);
            previa = dados;
            proximo = dados.segmento.proximo;
            mensagem.textContent = dados.propostas.length
                ? 'Confira as atribuições e pendências antes de confirmar.'
                : 'Nenhuma nova atribuição para confirmar.';
        } catch (erro) {
            if (contexto === pedido && !painel.hidden) {
                mensagem.textContent = mensagemUsuario(erro.message);
                reabrirLote = true;
            }
        } finally {
            ocupada = false;
            atualizarControles();
        }
    }

    prever.addEventListener('click', () => abrirLote(null));
    reiniciar.addEventListener('click', () => abrirLote(null));
    refazer.addEventListener('click', () => abrirLote(cursorAtual));
    avancar.addEventListener('click', () => {
        if (proximo) abrirLote(proximo);
    });

    formulario.addEventListener('submit', async (evento) => {
        evento.preventDefault();
        if (ocupada || !previa?.propostas.length || !motivoValido()) return;
        const pedido = contexto;
        const lote = previa;
        mensagem.textContent = 'Confirmando as atribuições…';
        ocupada = true;
        atualizarControles();
        try {
            const dados = await enviar('semanal_confirmar', {
                inicio: pedido.inicio, token: lote.token, motivo: motivo.value.trim(), segmentado: true, apos: lote.segmento.apos,
            });
            if (contexto !== pedido || painel.hidden) return;
            if (!Number.isInteger(dados.alocadas) || typeof dados.idempotente !== 'boolean') {
                throw new Error('Não foi possível confirmar a alteração.');
            }
            limparPrevia();
            const atribuicoes = dados.alocadas === 1 ? 'atribuição confirmada' : 'atribuições confirmadas';
            mensagem.textContent = `${dados.alocadas} ${atribuicoes}${dados.idempotente ? ' anteriormente' : ''} neste lote.`;
            progresso.textContent = proximo ? 'Há viagens posteriores para analisar na semana.'
                : 'Fim da consulta. Volte ao início para revisar pendências.';
            await app.carregarFrota();
        } catch (erro) {
            if (contexto !== pedido || painel.hidden) return;
            if (erro.httpStatus === 409) {
                limparPrevia();
                reabrirLote = true;
                progresso.textContent = '';
                proximo = null;
                mensagem.textContent = `${mensagemUsuario(erro.message)} Gere uma nova prévia.`;
            } else {
                mensagem.textContent = mensagemUsuario(erro.message);
            }
        } finally {
            ocupada = false;
            atualizarControles();
        }
    });

    motivo.addEventListener('input', atualizarControles);
    fechar.addEventListener('click', () => {
        fecharPainel();
        if (!prever.disabled) prever.focus();
    });
    window.addEventListener('pageshow', (evento) => {
        if (evento.persisted) fecharPainel();
    });
    window.frotaSemanal = {atualizarPeriodo};
})();
