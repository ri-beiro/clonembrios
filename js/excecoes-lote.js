(() => {
    const mensagemUsuario = valor => {
        if (typeof app !== 'undefined' && typeof app.mensagemOperacional === 'function') return app.mensagemOperacional(valor);
        console.warn('[MBEscala] Mensagem de operação', valor);
        return 'Não foi possível concluir a operação. Confira os dados e tente novamente.';
    };
    const modal = document.getElementById('modal-excecoes-lote');
    if (!modal) return;
    const obter = (id) => document.getElementById(`excecoes-lote-${id}`);
    const data = obter('data');
    const tipo = obter('tipo');
    const evento = obter('evento');
    const motivo = obter('motivo');
    const status = obter('status');
    const resultado = obter('resultado');
    const impedimentos = obter('impedimentos');
    const recibos = obter('recibos');
    const confirmacao = obter('confirmacao');
    let sessao = null;
    let previa = null;
    let cursorAposEscala = 0;
    let ocupada = false;

    function motivoValido() {
        const tamanho = [...motivo.value.trim()].length;
        return tamanho >= 8 && tamanho <= 200;
    }

    function controles() {
        data.disabled = ocupada;
        tipo.disabled = ocupada;
        evento.disabled = ocupada;
        motivo.disabled = ocupada;
        obter('buscar').disabled = ocupada || !data.value;
        obter('prever').disabled = ocupada || !evento.value;
        obter('confirmar').disabled = ocupada || !previa?.publicavel || !motivoValido();
        resultado.setAttribute('aria-busy', String(ocupada));
    }

    function limparPrevia() {
        previa = null;
        motivo.value = '';
        resultado.hidden = true;
        confirmacao.hidden = true;
        recibos.replaceChildren();
    }

    function reiniciarBusca() {
        limparPrevia();
        cursorAposEscala = 0;
        evento.replaceChildren();
        obter('consulta').hidden = true;
        status.textContent = '';
    }

    function texto(tipo, valor) {
        const elemento = document.createElement(tipo);
        elemento.textContent = valor;
        return elemento;
    }

    function descrever(alocacao, viagem = null) {
        if (!alocacao) {
            const pend = viagem?.motivo_pendencia ? ` (${viagem.motivo_pendencia})` : '';
            return `Permanece Extra Pendente${pend} — programação preservada.`;
        }
        return `Motorista ${alocacao.motorista?.nome ?? '—'} · Veículo ${alocacao.veiculo?.nome ?? '—'} · Ajudante ${alocacao.ajudante?.nome ?? '—'}`;
    }

    function renderizar(dados) {
        obter('viagens').replaceChildren(...dados.viagens.map(v => {
            const tr = document.createElement('tr');
            const janela = `${v.data} · ${app._horaProgramada(v.hora_saida)} · ${app._duracaoProgramada(v.duracao_hs)}`;
            tr.insertCell().append(texto('strong', `${v.rota} · Viagem #${v.id_escala}`), texto('p', janela));
            tr.insertCell().textContent = descrever(v.atual);
            tr.insertCell().textContent = descrever(v.proposto, v);
            return tr;
        }));
        impedimentos.replaceChildren(...dados.impedimentos.map(p => texto('li', p)));
        impedimentos.hidden = dados.impedimentos.length === 0;
        obter('lista').hidden = dados.viagens.length === 0;
        resultado.hidden = false;
        confirmacao.hidden = !dados.publicavel || !dados.viagens.length;
        const seg = dados.segmento;
        const resumoSeg = seg && seg.total_afetadas > seg.analisadas
            ? ` (segmento: ${seg.analisadas} de ${seg.total_afetadas} viagens; restantes após este lote: ${seg.posteriores})`
            : '';
        status.textContent = confirmacao.hidden
            ? 'Confira os impedimentos antes de replanejar.'
            : `Revise a proposta das ${dados.viagens.length} viagens${resumoSeg} antes de confirmar o lote.`;
    }

    function requisitar(acao, corpo) {
        const url = `${app.API_URL}/excecoes/${acao}`;
        const signal = AbortSignal.timeout(45000);
        if (!corpo) return app._fetchJson(url, {signal});
        return app._fetchJson(url, {
            method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify(corpo), signal,
        });
    }

    async function executar(mensagem, acao) {
        if (ocupada || !sessao) return;
        const contexto = sessao;
        ocupada = true;
        status.textContent = mensagem;
        controles();
        try {
            const [dados, concluir] = await acao();
            if (!modal.open || sessao !== contexto) return;
            if (dados.cd !== contexto.cd || dados.status !== 'sucesso') {
                throw new Error('Não foi possível conferir o replanejamento.');
            }
            concluir(dados);
        } catch (erro) {
            if (!modal.open || sessao !== contexto) return;
            if (erro.httpStatus === 409) limparPrevia();
            status.textContent = erro.httpStatus === 409 ? `${mensagemUsuario(erro.message)} Prepare uma nova prévia.` : mensagemUsuario(erro.message);
        } finally {
            ocupada = false;
            controles();
        }
    }

    document.getElementById('abrir-excecoes-lote').addEventListener('click', () => {
        sessao = {cd: app.session.sigla_cd};
        reiniciarBusca();
        data.value = app._dataFrotaISO(new Date());
        tipo.value = 'atestado';
        atualizarTipo();
        controles();
        modal.showModal();
    });
    modal.addEventListener('close', () => { sessao = null; });
    function atualizarTipo() {
        const horas = tipo.value === 'declaracao_horas';
        obter('titulo').textContent = horas ? 'Replanejar viagens por declaração de horas' : 'Replanejar viagens por atestado';
        obter('buscar').textContent = horas ? 'Buscar declarações de horas' : 'Buscar atestados';
        obter('data-label').textContent = horas ? 'Data da declaração' : 'Data do atestado';
        obter('evento-label').textContent = horas ? 'Declaração registrada' : 'Atestado registrado';
        obter('tabela').setAttribute('aria-label', horas ? 'Viagens afetadas pela declaração de horas' : 'Viagens afetadas pelo atestado');
    }
    tipo.addEventListener('change', () => { atualizarTipo(); reiniciarBusca(); controles(); });
    data.addEventListener('change', () => { reiniciarBusca(); controles(); });
    evento.addEventListener('change', () => { limparPrevia(); cursorAposEscala = 0; status.textContent = ''; controles(); });
    motivo.addEventListener('input', controles);

    obter('busca').addEventListener('submit', e => {
        e.preventDefault();
        if (ocupada || !data.value) return;
        const dia = data.value;
        const horas = tipo.value === 'declaracao_horas';
        reiniciarBusca();
        executar(horas ? 'Buscando declarações registradas…' : 'Buscando atestados registrados…', async () => [
            await requisitar(`lote_eventos?data=${encodeURIComponent(dia)}&tipo=${encodeURIComponent(tipo.value)}`),
            dados => {
                if (dados.data !== dia || !Array.isArray(dados.eventos)) throw new Error('Consulta incompleta.');
                evento.replaceChildren(new Option(horas ? 'Selecione uma declaração' : 'Selecione um atestado', ''), ...dados.eventos.map(a => {
                    const intervalo = horas ? ` · ${a.hora_inicio}–${a.hora_fim}` : '';
                    return new Option(`${a.motorista ?? `Motorista #${a.id_motorista}`}${intervalo} · ${a.viagens_afetadas} viagens · #${a.id_evento}`, a.id_evento);
                }));
                obter('consulta').hidden = !dados.eventos.length;
                status.textContent = dados.eventos.length ? 'Selecione a ocorrência para consultar as viagens.'
                    : (horas ? 'Nenhuma declaração registrada na data selecionada.' : 'Nenhum atestado com viagens vinculadas na data selecionada.');
            },
        ]);
    });

    obter('consulta').addEventListener('submit', e => {
        e.preventDefault();
        if (ocupada || !evento.value) return;
        const id_evento = Number(evento.value);
        limparPrevia();
        executar('Verificando as viagens e os substitutos…', async () => [
            await requisitar('lote_previa', {id_evento, segmentado: true, apos_escala: cursorAposEscala, permitir_parcial: true}),
            dados => {
                if (dados.id_evento !== id_evento || typeof dados.token !== 'string'
                    || !Array.isArray(dados.viagens) || !Array.isArray(dados.impedimentos)) {
                    throw new Error('Prévia incompleta.');
                }
                previa = dados;
                renderizar(dados);
            },
        ]);
    });

    confirmacao.addEventListener('submit', e => {
        e.preventDefault();
        if (ocupada || !previa?.publicavel || !motivoValido()) return;
        const proximoCursor = previa.segmento?.proximo_cursor ?? null;
        const corpo = {
            id_evento: previa.id_evento,
            token: previa.token,
            motivo: motivo.value.trim(),
            segmentado: true,
            apos_escala: cursorAposEscala,
            permitir_parcial: true,
        };
        executar('Confirmando as viagens do lote…', async () => [
            await requisitar('lote_confirmar', corpo),
            dados => {
                if (dados.id_evento !== corpo.id_evento || !Array.isArray(dados.recibos)) throw new Error('Recibo incompleto.');
                limparPrevia();
                if (proximoCursor !== null) {
                    cursorAposEscala = Number(proximoCursor);
                    status.textContent = 'Segmento confirmado. Clique em "Preparar prévia do lote" para o próximo segmento de até 8 viagens.';
                } else {
                    cursorAposEscala = 0;
                    status.textContent = dados.reexecutada ? 'Lote já confirmado. Recibos recuperados.' : 'Lote confirmado.';
                }
                recibos.replaceChildren(...dados.recibos.map(r => texto('li', `Viagem #${r.id_escala} · Recibo ${r.id_recibo}`)));
                app.fetchDashboard();
            },
        ]);
    });
})();
