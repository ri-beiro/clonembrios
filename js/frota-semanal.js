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
    const LIMITE_INICIAL = 5;
    const barra = obter('barra');
    const continuar = obter('continuar');
    let estado = null, tentativa = 0, confirmacaoIncerta = false, gravou = false;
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
        estado = null; tentativa = 0; confirmacaoIncerta = false; gravou = false;
        analisadas.clear(); historico.replaceChildren(); dias.replaceChildren(); acumuladas.replaceChildren();
        barra.max = 1; barra.value = 0; obter('total').textContent = '';
    }
    function registrarLote(dados) {
        for (const p of dados.propostas) analisadas.set(p.id_escala, {...p, situacao:'Proposta'});
        for (const p of dados.pendencias) analisadas.set(p.id_escala, {...p, situacao:'Pendente'});
        atualizarTotais();
    }
    function atualizarTotais() {
        const registros = [...analisadas.values()];
        const confirmadas = registros.filter(p => p.situacao === 'Confirmada').length;
        const propostas = registros.filter(p => p.situacao === 'Proposta').length;
        const pendentes = registros.filter(p => ['Pendente','Não confirmada'].includes(p.situacao));
        const total = estado?.sem_veiculo;
        barra.max = Math.max(1, total ?? registros.length);
        barra.value = Math.min(barra.max, registros.length);
        obter('total').textContent = `${registros.length}/${total ?? 'total a conferir'} viagens analisadas nesta consulta · ${confirmadas} confirmadas · ${propostas} propostas ainda não confirmadas · ${pendentes.length} pendentes ou não confirmadas. ${estado ? `${estado.alocadas} já alocadas no início.` : ''}`;
        acumuladas.replaceChildren(...pendentes.map(p => {
            const li = document.createElement('li');
            li.textContent = `${app._formatDateBr(p.data_escala)} · ${viagem(p)} · ${p.motivo || 'Proposta não confirmada pelo usuário.'}`;
            return li;
        }));
        if (!estado) return;
        dias.replaceChildren(...Array.from({length:7}, (_,i) => {
            const dt = new Date(`${contexto.inicio}T12:00:00Z`); dt.setUTCDate(dt.getUTCDate()+i);
            const data = dt.toISOString().slice(0,10);
            const base = estado.dias.find(d => d.data === data);
            const itens = registros.filter(p => p.data_escala === data);
            const div = document.createElement('div');
            div.textContent = `${app._formatDateBr(data)} · ${itens.length}/${base?.sem_veiculo ?? 0} analisadas · ${itens.filter(p => p.situacao === 'Confirmada').length} confirmadas`;
            return div;
        }));
    }
    function falhaTempo(erro) {
        return [502,503,504].includes(erro.httpStatus) || ['TimeoutError','AbortError','TypeError'].includes(erro.name);
    }
    function contextoValido(pedido) { return contexto === pedido && painel.open; }
    async function lerEstado(pedido) {
        const dados = await app._fetchJson(`${app.API_URL}/veiculo_alocacao/semanal_estado?inicio=${encodeURIComponent(pedido.inicio)}`, {cache:'no-store', signal:AbortSignal.timeout(15000)});
        if (dados.sigla_cd !== pedido.cd || dados.inicio !== pedido.inicio || dados.fim !== pedido.fim || !Array.isArray(dados.dias) || !Number.isInteger(dados.sem_veiculo) || !Number.isInteger(dados.alocadas)) throw new Error('Não foi possível conferir a semana.');
        return dados;
    }
    let limiteLote = LIMITE_INICIAL;

    function motivoValido() {
        const tamanho = [...motivo.value.trim()].length;
        return tamanho >= 8 && tamanho <= 200;
    }

    function atualizarControles() {
        prever.disabled = !contexto || ocupada;
        fechar.disabled = ocupada;
        confirmar.disabled = ocupada || !previa?.propostas.length || !motivoValido();
        motivo.disabled = ocupada || confirmacaoIncerta;
        resultado.setAttribute('aria-busy', String(ocupada));
        avancar.hidden = !proximo;
        avancar.disabled = ocupada || confirmacaoIncerta;
        avancar.textContent = previa?.propostas.length ? 'Avançar sem confirmar este lote' : 'Abrir próximo lote';
        reiniciar.hidden = !cursorAtual;
        reiniciar.disabled = ocupada || confirmacaoIncerta;
        refazer.hidden = !reabrirLote;
        refazer.disabled = ocupada || confirmacaoIncerta;
        navegacao.hidden = !cursorAtual && !proximo && !reabrirLote;
    }

    function limparPrevia() {
        previa = null;
        formulario.reset();
        confirmar.textContent = 'Confirmar atribuições';
        formulario.hidden = true;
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
        limparPrevia();
        zerarConsulta();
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
        limiteLote = LIMITE_INICIAL;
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

    async function abrirLote(apos, novo = false) {
        if (!contexto || ocupada || confirmacaoIncerta) return;
        const pedido = contexto;
        if (novo) { const atualizar = gravou; zerarConsulta(); gravou = atualizar; limiteLote = LIMITE_INICIAL; }
        const precisaConferir = !estado || reabrirLote;
        limparPrevia();
        cursorAtual = apos;
        proximo = null;
        reabrirLote = false;
        progresso.textContent = '';
        aplicarVisibilidade(true);
        mensagem.textContent = `Preparando lote ${tentativa+1} (até ${limiteLote} viagens)…`;
        const inicioTempo = Date.now();
        let registro = null;
        let cronometro = null;
        let continuarApos = false;
        ocupada = true;
        atualizarControles();
        try {
            if (precisaConferir) {
                const leitura = await lerEstado(pedido);
                if (!contextoValido(pedido)) return;
                if (!estado) { estado = leitura; atualizarTotais(); }
                if (leitura.planejamento_ativo !== false) {
                    mensagem.textContent = 'Há processamento ativo ou a trava não pôde ser conferida. Nenhuma nova prévia foi enviada. Use Refazer prévia deste lote quando estiver livre.';
                    reabrirLote = true;
                    log('Prévia não enviada: trava de planejamento ocupada ou não confirmada.');
                    return;
                }
            }
            const numero = ++tentativa;
            registro = log(`Lote ${numero} · até ${limiteLote} viagens · ${apos ? 'após '+app._formatDateBr(apos.data)+' / #'+apos.id_escala : 'início da semana'} · processando…`);
            mensagem.textContent = `Lote ${numero} em processamento — até ${limiteLote} viagens. A prévia não grava atribuições.`;
            cronometro = setInterval(() => { if (contextoValido(pedido)) mensagem.textContent = `Lote ${numero} em processamento · ${Math.floor((Date.now()-inicioTempo)/1000)}s · até ${limiteLote} viagens. A prévia não grava atribuições.`; }, 1000);
            const dados = await enviar('semanal_previa', {inicio: pedido.inicio, segmentado: true, apos, limite: limiteLote});
            if (!contextoValido(pedido)) return;
            if (dados.sigla_cd !== pedido.cd || dados.inicio !== pedido.inicio || dados.fim !== pedido.fim
                || typeof dados.token !== 'string' || !Number.isInteger(dados.segmento?.analisadas)
                || dados.segmento.limite !== limiteLote
                || !Array.isArray(dados.propostas) || !Array.isArray(dados.pendencias)
                || dados.compatibilidade_fisica !== 'UNKNOWN' || !Number.isInteger(dados.resumo?.processadas)) {
                throw new Error('Não foi possível conferir a prévia.');
            }
            console.info('[MBEscala/Frota] Prévia', {semana:pedido.inicio,lote:numero,limite:limiteLote,servidor_ms:dados.duracao_ms,analisadas:dados.segmento.analisadas});
            renderizar(dados);
            registrarLote(dados);
            registro.textContent = `Lote ${numero} · ${dados.segmento.analisadas} analisadas · ${dados.propostas.length} propostas · ${dados.pendencias.length} pendências · ${((Date.now()-inicioTempo)/1000).toFixed(1)}s`;
            previa = dados;
            proximo = dados.segmento.proximo;
            mensagem.textContent = dados.propostas.length
                ? 'Confira as atribuições e pendências antes de confirmar.'
                : proximo ? 'Nenhuma atribuição neste lote. Avance para continuar a análise.' : 'Fim da consulta. Confira as pendências acumuladas.';
            continuarApos = !dados.propostas.length && !!proximo;
        } catch (erro) {
            if (contextoValido(pedido)) {
                if (registro) registro.textContent += ` · interrompido (${erro.httpStatus || erro.name || 'erro'}; ${((Date.now()-inicioTempo)/1000).toFixed(1)}s)`;
                if (falhaTempo(erro)) {
                    limiteLote = limiteLote > 3 ? 3 : 1;
                    mensagem.textContent = `Servidor não respondeu a tempo. A prévia não grava atribuições. Aguarde a liberação do processamento anterior e use Refazer prévia deste lote (até ${limiteLote} viagem(ns)).`;
                } else {
                    mensagem.textContent = mensagemUsuario(erro.message);
                }
                reabrirLote = true;
            }
        } finally {
            if (cronometro !== null) clearInterval(cronometro);
            ocupada = false;
            atualizarControles();
            if (continuarApos && continuar.checked && contextoValido(pedido)) agendarProximo(pedido);
        }
    }

    function agendarProximo(pedido) {
        // Somente leitura; permite desmarcar a continuidade ou fechar antes do próximo lote.
        const destino = proximo; const rodada = tentativa;
        setTimeout(() => { if (continuar.checked && contextoValido(pedido) && !ocupada && proximo === destino && tentativa === rodada && proximo && !previa?.propostas.length && !confirmacaoIncerta) abrirLote(proximo); }, 400);
    }

    prever.addEventListener('click', () => abrirLote(null, true));
    reiniciar.addEventListener('click', () => abrirLote(null, true));
    refazer.addEventListener('click', () => abrirLote(cursorAtual));
    avancar.addEventListener('click', () => {
        if (!proximo || ocupada || confirmacaoIncerta) return;
        if (previa) {
            for (const p of previa.propostas) if (analisadas.has(p.id_escala)) analisadas.get(p.id_escala).situacao = 'Não confirmada';
            atualizarTotais();
        }
        abrirLote(proximo);
    });

    formulario.addEventListener('submit', async (evento) => {
        evento.preventDefault();
        if (ocupada || !previa?.propostas.length || !motivoValido()) return;
        const pedido = contexto;
        const lote = previa;
        let confirmado = false;
        mensagem.textContent = 'Confirmando as atribuições…';
        ocupada = true;
        atualizarControles();
        try {
            if (confirmacaoIncerta) {
                const leitura = await lerEstado(pedido);
                if (!contextoValido(pedido)) return;
                if (leitura.planejamento_ativo !== false) {
                    mensagem.textContent = 'O processamento anterior ainda pode estar ativo. Nenhuma confirmação reenviada.';
                    return;
                }
            }
            const dados = await enviar('semanal_confirmar', {
                inicio: pedido.inicio, token: lote.token, motivo: motivo.value.trim(), segmentado: true, apos: lote.segmento.apos, limite: lote.segmento.limite,
            });
            if (!contextoValido(pedido)) return;
            if (!Number.isInteger(dados.alocadas) || typeof dados.idempotente !== 'boolean') {
                throw new Error('Não foi possível confirmar a alteração.');
            }
            if (dados.alocadas !== lote.propostas.length) throw new Error('O total de atribuições precisa ser conferido.');
            for (const p of lote.propostas) if (analisadas.has(p.id_escala)) analisadas.get(p.id_escala).situacao = 'Confirmada';
            confirmacaoIncerta = false; gravou = true; confirmado = true;
            atualizarTotais();
            log(`Confirmação do lote ${tentativa}: ${dados.alocadas} atribuições${dados.idempotente ? ' (recibo anterior)' : ''}.`);
            limparPrevia();
            const atribuicoes = dados.alocadas === 1 ? 'atribuição confirmada' : 'atribuições confirmadas';
            mensagem.textContent = `${dados.alocadas} ${atribuicoes}${dados.idempotente ? ' anteriormente' : ''} neste lote.`;
            progresso.textContent = proximo ? 'Há viagens posteriores para analisar na semana.'
                : 'Fim da consulta. Volte ao início para revisar pendências.';
            // A matriz será recarregada ao fechar o pop-up, sem disputar recursos com cada lote.
        } catch (erro) {
            if (!contextoValido(pedido)) return;
            if (erro.httpStatus === 409 && !confirmacaoIncerta) {
                for (const p of lote.propostas) if (analisadas.has(p.id_escala)) analisadas.get(p.id_escala).situacao = 'Não confirmada';
                atualizarTotais();
                limparPrevia();
                reabrirLote = true;
                progresso.textContent = '';
                proximo = null;
                mensagem.textContent = `${mensagemUsuario(erro.message)} Gere uma nova prévia.`;
            } else {
                // Depois de um erro indeterminado, conservar token e motivo; nunca avançar nem reenviar sozinho.
                confirmacaoIncerta = true;
                gravou = true; // atualizar a matriz ao fechar, inclusive se a resposta se perdeu.
                confirmar.textContent = 'Conferir/repetir confirmação deste lote';
                mensagem.textContent = 'Confirmação não comprovada. Não avance. Você pode fechar e consultar a matriz ou repetir explicitamente a mesma confirmação (token e motivo preservados).';
                log(`Confirmação do lote ${tentativa} não comprovada (${erro.httpStatus || erro.name || 'erro'}).`);
            }
        } finally {
            ocupada = false;
            atualizarControles();
            if (confirmado && continuar.checked && contextoValido(pedido) && proximo) agendarProximo(pedido);
        }
    });

    motivo.addEventListener('input', atualizarControles);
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
