(() => {
    const mensagemUsuario = valor => {
        if (typeof app !== 'undefined' && typeof app.mensagemOperacional === 'function') return app.mensagemOperacional(valor);
        console.warn('[MBEscala] Mensagem de operação', valor);
        return 'Não foi possível concluir a operação. Confira os dados e tente novamente.';
    };
    const painel = document.getElementById('modal-publicacoes');
    if (!painel) return;

    const elemento = id => document.getElementById(`publicacoes-${id}`);
    const data = elemento('data');
    const versao = elemento('versao');
    const status = elemento('status');
    const resultado = elemento('resultado');
    const confirmar = elemento('confirmar');
    const controles = [...elemento('controles').querySelectorAll('input, button')];
    let proposta = null;
    let request = null;
    let publicando = false;

    function mensagem(destino, tag, texto) {
        const el = document.createElement(tag);
        el.textContent = texto;
        destino.append(el);
        return el;
    }

    function renderizar(snapshot, introducao, impedimentos = []) {
        resultado.replaceChildren();
        mensagem(resultado, 'h4', introducao);
        if (impedimentos.length) {
            const lista = document.createElement('ul');
            impedimentos.forEach(item => mensagem(lista, 'li', item.rota ? `${item.rota} · ${item.motivo}` : item.motivo));
            resultado.append(lista);
        }
        if (!snapshot) return;
        snapshot.viagens.forEach(viagem => {
            const linha = document.createElement('details');
            mensagem(linha, 'summary', [viagem.rota, viagem.status_escala, viagem.horario_saida].filter(Boolean).join(' · '));
            const itens = document.createElement('ul');
            mensagem(itens, 'li', `Motorista: ${viagem.motorista?.nome || 'Sem atribuição'}`);
            mensagem(itens, 'li', `Veículo: ${[viagem.veiculo?.placa, viagem.veiculo?.tipo].filter(Boolean).join(' · ') || 'Sem atribuição'}`);
            if (viagem.ajudante) mensagem(itens, 'li', `Ajudante: ${viagem.ajudante.identificacao} · ${viagem.ajudante.empresa}`);
            if (viagem.duracao_hs !== null) mensagem(itens, 'li', `Duração planejada: ${viagem.duracao_hs} h`);
            if (viagem.revisao_jornada_planejada) mensagem(itens, 'li', `Revisão do planejamento da jornada: ${viagem.revisao_jornada_planejada}`);
            if (viagem.dados_paradas === 'nao_informado') mensagem(itens, 'li', 'Paradas sem dados registrados');
            viagem.paradas_cadastro_na_publicacao.forEach(parada => {
                const caixas = parada.caixas_previstas == null ? 'CXS não informada' : `${parada.caixas_previstas} CXS`;
                const offload = parada.offload_minutos == null ? 'offload não informado' : `${parada.offload_minutos} min de offload`;
                mensagem(itens, 'li', [parada.sigla, caixas, offload].filter(Boolean).join(' · '));
            });
            linha.append(itens);
            resultado.append(linha);
        });
    }

    function limparPrevia() {
        proposta = null;
        if (confirmar) confirmar.hidden = true;
    }

    async function api(acao, endereco, payload, signal) {
        const options = {
            signal,
            method: payload ? 'POST' : 'GET',
            ...(payload ? {headers: {'Content-Type': 'application/json'}, body: JSON.stringify(payload)} : {})
        };
        const resposta = await fetch(`/api/publicacoes/${acao}${endereco}`, options);
        const dados = await resposta.json().catch(() => null);
        if (!resposta.ok || dados?.status !== 'sucesso') {
            const erro = new Error(dados?.msg || `Falha ao consultar publicações (HTTP ${resposta.status}).`);
            erro.httpStatus = resposta.status;
            throw erro;
        }
        return dados;
    }

    function mostrarPublicacao(publicacao) {
        if (!publicacao) {
            renderizar(null, 'Nenhuma versão publicada para esta data.');
            return;
        }
        renderizar(publicacao.snapshot, `Versão ${publicacao.versao} · ${publicacao.snapshot.viagens.length} viagens`);
        resultado.children[0].after(Object.assign(document.createElement('p'), {
            textContent: `${publicacao.publicado_em_utc} UTC · Usuário ${publicacao.id_usuario} · ${publicacao.motivo}`
        }));
    }

    async function buscar(acao) {
        if (publicando || !data.reportValidity() || (acao === 'consultar' && !versao.reportValidity())) return;
        request?.abort();
        const atual = new AbortController();
        request = atual;
        limparPrevia();
        resultado.replaceChildren();
        status.textContent = acao === 'previa' ? 'Verificando a programação…' : 'Carregando versão…';
        const dia = data.value;
        try {
            if (acao === 'consultar') {
                const parametros = new URLSearchParams({data: dia});
                if (versao.value) parametros.set('versao', versao.value);
                const dados = await api(acao, `?${parametros}`, null, atual.signal);
                if (atual.signal.aborted) return;
                mostrarPublicacao(dados.publicacao);
            } else {
                const dados = await api(acao, '', {data: dia}, atual.signal);
                if (atual.signal.aborted) return;
                renderizar(dados.snapshot, dados.sem_alteracao ? 'Programação igual à última versão publicada'
                    : `Prévia da versão ${dados.versao_base + 1} · ${dados.snapshot.viagens.length} viagens`, dados.impedimentos);
                if (dados.publicavel) {
                    proposta = {data: dia, versao_base: dados.versao_base, hash_snapshot: dados.hash_snapshot};
                    elemento('motivo').value = '';
                    confirmar.hidden = false;
                }
            }
            status.textContent = '';
        } catch (erro) {
            if (!atual.signal.aborted) status.textContent = mensagemUsuario(erro.message);
        }
    }

    confirmar?.addEventListener('submit', async evento => {
        evento.preventDefault();
        if (publicando || !proposta || proposta.data !== data.value) return;
        publicando = true;
        const botoes = [confirmar.querySelector('button'), ...controles];
        botoes.forEach(campo => { campo.disabled = true; });
        status.textContent = 'Publicando versão…';
        try {
            const dados = await api('publicar', '', {...proposta, motivo: elemento('motivo').value});
            limparPrevia();
            versao.value = '';
            mostrarPublicacao(dados.publicacao);
            status.textContent = dados.reexecutada ? 'Versão já registrada.' : 'Versão publicada.';
        } catch (erro) {
            if (erro.httpStatus === 409) limparPrevia();
            status.textContent = mensagemUsuario(erro.message);
        } finally {
            botoes.forEach(campo => { campo.disabled = false; });
            publicando = false;
        }
    });

    elemento('consultar').addEventListener('click', () => buscar('consultar'));
    elemento('previa')?.addEventListener('click', () => buscar('previa'));
    data.addEventListener('input', () => {
        request?.abort();
        limparPrevia();
        resultado.replaceChildren();
        versao.value = '';
        status.textContent = '';
    });
    painel.addEventListener('close', () => request?.abort());
    document.querySelectorAll('[data-abrir-publicacoes]').forEach(botao => botao.addEventListener('click', () => {
        painel.showModal();
        if (!data.value) {
            data.value = new Intl.DateTimeFormat('sv-SE', {timeZone: 'America/Sao_Paulo',
                year: 'numeric', month: '2-digit', day: '2-digit'}).format(new Date());
        }
        buscar('consultar');
    }));
})();
