(() => {
    const mensagemUsuario = valor => {
        if (typeof app !== 'undefined' && typeof app.mensagemOperacional === 'function') return app.mensagemOperacional(valor);
        console.warn('[MBEscala] Mensagem de operação', valor);
        return 'Não foi possível concluir a operação. Confira os dados e tente novamente.';
    };
    const obter = (id) => document.getElementById(`audi-excecoes-${id}`);
    const painel = document.getElementById('audi-excecoes');
    if (!painel) return;

    const drawer = document.getElementById('modal-auditoria-rota');
    const status = obter('status');
    const resultado = obter('resultado');
    const formulario = obter('confirmar');
    const evento = obter('evento');
    const motivo = obter('motivo');
    const recursos = [['motorista', 'Motorista'], ['veiculo', 'Veículo'], ['ajudante', 'Ajudante']];
    let contexto = null;
    let previa = null;
    let ocupada = false;

    function visivel(pedido) {
        return contexto === pedido && pedido.cd === app.session.sigla_cd && drawer.classList.contains('open');
    }

    function alternativaSelecionada() {
        const valor = formulario.querySelector('input[name="alternativa_excecao"]:checked')?.value;
        return previa?.dados.alternativas.find((item) => String(item.id) === valor);
    }

    function motivoValido() {
        const tamanho = [...motivo.value.trim()].length;
        return tamanho >= 8 && tamanho <= 200;
    }

    function atualizarControles() {
        evento.disabled = ocupada;
        obter('gerar').disabled = !contexto || !evento.value || ocupada;
        obter('opcoes').disabled = ocupada;
        motivo.disabled = ocupada;
        obter('aplicar').disabled = ocupada || !alternativaSelecionada() || !motivoValido();
        resultado.setAttribute('aria-busy', String(ocupada));
    }

    function limparPrevia() {
        previa = null;
        formulario.reset();
        obter('atual').replaceChildren();
        obter('alternativas').replaceChildren();
        obter('impedimentos').replaceChildren();
        formulario.hidden = true;
        resultado.hidden = true;
    }

    function selecionarViagem(viagem) {
        contexto = Number.isInteger(viagem?.id) && viagem.id > 0 ? viagem : null;
        limparPrevia();
        evento.value = '';
        painel.hidden = !contexto;
        painel.open = false;
        status.textContent = '';
        obter('contexto').textContent = contexto
            ? `${contexto.cd} · Rota ${contexto.rota} · Viagem #${contexto.id} · ${app._formatDateBr(contexto.data)}`
            : '';
        atualizarControles();
    }

    function novoElemento(tipo, texto) {
        const elemento = document.createElement(tipo);
        elemento.textContent = texto;
        return elemento;
    }

    function textoRecurso(alocacao, chave, rotulo) {
        return `${rotulo} · ${alocacao?.[chave]?.nome ?? 'Sem vínculo'}`;
    }

    function opcao(alternativa) {
        const bloco = document.createElement('label');
        bloco.style.display = 'block';
        bloco.style.marginBlock = '8px';
        const radio = document.createElement('input');
        radio.type = 'radio';
        radio.name = 'alternativa_excecao';
        radio.value = String(alternativa.id);
        const descricao = recursos.map(([chave, rotulo]) => textoRecurso(alternativa, chave, rotulo)).join(' / ');
        const impacto = alternativa.impacto;
        const resumo = novoElemento('span', `Impacto · motoristas ${impacto.motoristas} · veículos ${impacto.veiculos} · ajudantes ${impacto.ajudantes} · folgas ${impacto.folgas} · minutos ${impacto.minutos}`);
        resumo.style.display = 'block';
        bloco.append(radio, novoElemento('span', ` ${descricao}`), resumo);
        if (alternativa.ocupacao) {
            const ocupacao = novoElemento('span', `Ocupação do veículo · ${alternativa.ocupacao.inicio} a ${alternativa.ocupacao.fim}`);
            ocupacao.style.display = 'block';
            bloco.append(ocupacao);
        }
        return bloco;
    }

    function renderizar(dados) {
        obter('atual').replaceChildren(...recursos.map(([chave, rotulo]) =>
            novoElemento('li', textoRecurso(dados.atual, chave, rotulo))));
        obter('impedimentos').replaceChildren(...dados.impedimentos.map((texto) => novoElemento('li', texto)));
        obter('limites').hidden = !dados.impedimentos.length;
        obter('alternativas').replaceChildren(...dados.alternativas.map(opcao));
        formulario.hidden = !dados.alternativas.length;
        resultado.hidden = false;
        const instrucao = dados.alternativas.length
            ? 'Compare os recursos atuais e selecione uma alternativa.'
            : 'Nenhuma alternativa válida encontrada.';
        status.textContent = dados.busca_limitada ? `${instrucao} A busca atingiu o limite de combinações.` : instrucao;
    }

    function enviar(acao, corpo) {
        return app._fetchJson(`${app.API_URL}/excecoes/${acao}`, {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify(corpo),
            signal: AbortSignal.timeout(45000),
        });
    }

    evento.addEventListener('change', () => {
        limparPrevia();
        status.textContent = '';
        atualizarControles();
    });

    obter('prever').addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!contexto || !evento.value || ocupada) return;
        const pedido = contexto;
        const eventoEscolhido = evento.value;
        limparPrevia();
        ocupada = true;
        status.textContent = 'Verificando alternativas…';
        atualizarControles();
        try {
            const dados = await enviar('previa', {id_escala: pedido.id, evento: eventoEscolhido});
            if (!visivel(pedido) || evento.value !== eventoEscolhido) return;
            if (Number(dados.id_escala) !== pedido.id || dados.sigla_cd !== pedido.cd || typeof dados.token !== 'string'
                || !Array.isArray(dados.alternativas) || !Array.isArray(dados.impedimentos)) {
                throw new Error('Não foi possível conferir a prévia.');
            }
            renderizar(dados);
            previa = {evento: eventoEscolhido, dados};
        } catch (erro) {
            if (visivel(pedido)) status.textContent = mensagemUsuario(erro.message);
        } finally {
            ocupada = false;
            atualizarControles();
        }
    });

    formulario.addEventListener('input', atualizarControles);
    formulario.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!contexto || !previa || ocupada || !motivoValido()) return;
        const alternativa = alternativaSelecionada();
        if (!alternativa) return;
        const pedido = contexto;
        const corpo = {
            id_escala: pedido.id,
            evento: previa.evento,
            token: previa.dados.token,
            alternativa: alternativa.id,
            motivo: motivo.value.trim(),
        };
        ocupada = true;
        status.textContent = 'Confirmando replanejamento…';
        atualizarControles();
        try {
            const dados = await enviar('confirmar', corpo);
            if (!visivel(pedido)) return;
            if (dados.status !== 'sucesso' || typeof dados.idempotente !== 'boolean') {
                throw new Error('Não foi possível confirmar a alteração.');
            }
            limparPrevia();
            status.textContent = dados.idempotente ? 'Replanejamento já confirmado.' : 'Replanejamento confirmado.';
            await app.fetchDashboard();
        } catch (erro) {
            if (!visivel(pedido)) return;
            if (erro.httpStatus === 409) {
                limparPrevia();
                status.textContent = `${mensagemUsuario(erro.message)} Gere uma nova prévia.`;
            } else {
                status.textContent = mensagemUsuario(erro.message);
            }
        } finally {
            ocupada = false;
            atualizarControles();
        }
    });

    window.excecoesIntegradas = {selecionarViagem};
})();
