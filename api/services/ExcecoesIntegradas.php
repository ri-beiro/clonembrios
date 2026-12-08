<?php
declare(strict_types=1);

require_once __DIR__ . '/EscalaEngine.php';

/** Replanejamento assistido de uma viagem futura, com data e horários preservados. */
final class ExcecoesIntegradas
{
    private const EVENTOS = [
        'falta_motorista'=>'motorista', 'atestado'=>'motorista', 'declaracao_horas'=>'motorista',
        'ferias_licenca'=>'motorista', 'restricao_medica'=>'motorista', 'treinamento'=>'motorista',
        'ajudante_ausente'=>'ajudante', 'manutencao'=>'veiculo',
        'atraso'=>null, 'rota_alterada'=>null, 'falta_recurso'=>null,
    ];
    private const LIMITE_CADASTRO = 50;
    private const LIMITE_RECURSO = 4;
    private const LIMITE_ALTERNATIVAS = 5;
    private readonly EscalaEngine $engine;

    public function __construct(private readonly PDO $db, private readonly string $cd)
    {
        $this->engine = new EscalaEngine($db, $cd);
    }

    public function prever(int $id, string $evento): array
    {
        $this->validarPedido($id, $evento);
        return $this->transacao(fn () => $this->calcular($id, $evento));
    }

    public function confirmar(int $id, string $evento, mixed $token, mixed $alternativa, mixed $motivo, int $ator): array
    {
        $this->validarPedido($id, $evento);
        if ($ator <= 0 || !$this->hashValido($token) || !$this->hashValido($alternativa)
            || !is_string($motivo) || !mb_check_encoding($motivo, 'UTF-8')
            || mb_strlen(trim($motivo)) < 8 || mb_strlen(trim($motivo)) > 200) {
            throw new InvalidArgumentException('Informe uma alternativa da prévia e motivo de 8 a 200 caracteres.');
        }
        $motivo = trim($motivo);
        return $this->transacao(function () use ($id, $evento, $token, $alternativa, $motivo, $ator): array {
            // Resolver o CD e a identidade da viagem antes de consultar um recibo.
            $escala = $this->escala($id);
            $recibo = $this->linhas('SELECT evento,id_usuario,motivo,alternativa FROM replanejamento_excecoes_mbescala
                WHERE sigla_cd=? AND id_escala=? AND token=? FOR UPDATE', [$this->cd,$id,$token])[0] ?? null;
            if ($recibo) {
                $confirmada = json_decode($recibo['alternativa'], true, 512, JSON_THROW_ON_ERROR);
                if ((int)$recibo['id_usuario'] !== $ator || $recibo['motivo'] !== $motivo
                    || $recibo['evento'] !== $evento || $confirmada['id'] !== $alternativa) {
                    throw new DomainException('Esta prévia já foi confirmada. Atualize a viagem.');
                }
                return $this->resposta($confirmada, true);
            }
            $previa = $this->calcular($id, $evento, $escala);
            $opcao = array_column($previa['alternativas'], null, 'id')[$alternativa] ?? null;
            if (!hash_equals($previa['token'], $token) || $opcao === null) {
                throw new DomainException('A viagem ou os recursos mudaram. Gere uma nova prévia.');
            }
            $r = $this->engine->alocarManualmente($id, $opcao['motorista']['id'], $escala['data_escala'],
                null, null, $opcao['veiculo']['id'], $opcao['ajudante']['id'] ?? null, false);
            if (($r['status'] ?? '') !== 'sucesso') {
                throw new DomainException($r['msg'] ?? 'A alocação deixou de ser viável.');
            }
            $this->db->prepare('INSERT INTO replanejamento_excecoes_mbescala
                (sigla_cd,id_escala,token,evento,id_usuario,motivo,antes,alternativa,confirmado_em)
                VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP())')->execute([
                    $this->cd,$id,$token,$evento,$ator,$motivo,$this->json($previa['atual']),$this->json($opcao),
                ]);
            // A mesma representação no MySQL é retornada no reenvio.
            $gravada = $this->linhas('SELECT alternativa FROM replanejamento_excecoes_mbescala
                WHERE sigla_cd=? AND id_escala=? AND token=?', [$this->cd,$id,$token])[0]['alternativa'];
            return $this->resposta(json_decode($gravada, true, 512, JSON_THROW_ON_ERROR), false);
        });
    }

    private function calcular(int $id, string $evento, ?array $escala = null): array
    {
        $escala ??= $this->escala($id);
        $atual = $this->recursosAtuais($escala);
        $limite = false;
        $alternativas = [];
        $agora = new DateTimeImmutable();
        $impedimentos = $this->impedimentos($escala, $agora);
        if (!$impedimentos) {
            $alternativas = $this->alternativas($escala, $id, $evento, $atual, $agora, $limite);
            if (!$alternativas) {
                $impedimentos[] = 'Nenhuma substituição elegível nesta busca. Confira a disponibilidade, o evento e os vínculos.';
            }
        }
        $dados = [
            'status'=>'sucesso','sigla_cd'=>$this->cd,'id_escala'=>$id,'id_rota'=>$escala['id_rota'],
            'data_escala'=>$escala['data_escala'],'evento'=>$evento,'origem_evento'=>'declaracao_operacional',
            'atual'=>$atual,'alternativas'=>$alternativas,'impedimentos'=>$impedimentos,'busca_limitada'=>$limite,
        ];
        if (in_array(JornadaPernoite::MENSAGEM_REPOUSO, $impedimentos, true)) {
            $dados['codigo'] = JornadaPernoite::REPOUSO_NAO_COMPROVADO;
        }
        $dados['token'] = hash('sha256', $this->json([$dados,$escala]));
        return $dados;
    }

    private function alternativas(array $escala, int $id, string $evento, array $atual, DateTimeImmutable $agora, bool &$limite): array
    {
        // As categorias declaradas excluem o recurso afetado. Ocorrências registradas,
        // ocupações e paradas são verificadas pelos validadores da Matriz e da Frota.
        $excluir = self::EVENTOS[$evento];
        $rota = $escala + ['horario_saida'=>$escala['hora'],'duracao_estimada_hs'=>$escala['duracao']];
        $dia = $escala['data_escala'];
        $motoristas = $this->candidatos('SELECT id,nome FROM motoristas_mbescala
            WHERE sigla_cd=? AND status=\'Disponivel\' AND id<>? ORDER BY (id=?) DESC,posicao_fila,id',
            [$this->cd,$excluir==='motorista' ? (int)$escala['id_motorista'] : 0,$escala['id_motorista']],
            fn (array $m) => $this->engine->validarMotoristaDisponivel($m['id'],$rota,$dia,$id), $limite);
        $veiculos = $this->candidatos("SELECT v.id,v.placa AS nome,v.id_tipo_veiculo,t.tempo_carregamento_minutos,t.tempo_setup_minutos
            FROM veiculo_rotas_mbescala vr JOIN veiculos_mbescala v ON v.id=vr.id_veiculo AND v.sigla_cd=?
            JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
            WHERE vr.id_rota=? AND v.status='Disponivel' AND v.id<>?
            ORDER BY (v.id=?) DESC,(vr.prioridade='Primaria') DESC,v.id",
            [$this->cd,$escala['id_rota'],$excluir==='veiculo' ? (int)$escala['id_veiculo'] : 0,$escala['id_veiculo']],
            fn (array $v) => $this->engine->validarVeiculoDisponivel($v['id'],$rota,$dia,$escala['duracao'],$id), $limite);
        $ajudantes = MotoristaElegibilidade::exigeAjudante($rota) || $atual['ajudante'] !== null
            ? $this->candidatos('SELECT id,identificacao AS nome FROM ajudantes_mbescala WHERE sigla_cd=? AND id<>?
                ORDER BY (id=?) DESC,id',
                [$this->cd,$excluir==='ajudante' ? (int)$escala['id_ajudante'] : 0,$escala['id_ajudante']],
                fn (array $a) => $this->engine->validarAjudanteDisponivel($a['id'],$rota,$dia,$id), $limite)
            : [null];
        if (!$ajudantes && !MotoristaElegibilidade::exigeAjudante($rota)) $ajudantes = [null];

        $opcoes = [];
        foreach ($veiculos as $v) {
            $janela = OcupacaoVeiculo::intervalo($dia,$escala['hora'],(float)$escala['duracao'],0,
                (int)$v['tempo_carregamento_minutos'],(int)$v['tempo_setup_minutos']);
            if ($janela['inicio'] <= $agora) continue;
            foreach ($motoristas as $m) {
                if ($this->engine->validarTravasDebug($m['id'],$rota,$dia,$v['id_tipo_veiculo'],$id) !== true) continue;
                foreach ($ajudantes as $a) {
                    $opcao = $this->opcao($atual,$m,$v,$a,$janela);
                    if (array_sum($opcao['impacto']) > 0) $opcoes[] = $opcao;
                }
            }
        }
        usort($opcoes, static function (array $x, array $y): int {
            $ordem = static fn (array $op): array => [array_sum($op['impacto']),$op['impacto']['motoristas'],
                $op['impacto']['veiculos'],$op['motorista']['id'],$op['veiculo']['id'],$op['ajudante']['id'] ?? 0];
            return $ordem($x) <=> $ordem($y);
        });
        $limite = $limite || count($opcoes) > self::LIMITE_ALTERNATIVAS;
        return array_slice($opcoes, 0, self::LIMITE_ALTERNATIVAS);
    }

    private function candidatos(string $query, array $params, callable $elegivel, bool &$limite): array
    {
        $linhas = $this->linhas($query . ' LIMIT ' . (self::LIMITE_CADASTRO + 1) . ' FOR UPDATE', $params);
        $limite = $limite || count($linhas) > self::LIMITE_CADASTRO;
        $validos = [];
        foreach (array_slice($linhas, 0, self::LIMITE_CADASTRO) as $linha) {
            if (!$elegivel($linha)) continue;
            if (count($validos) === self::LIMITE_RECURSO) {
                $limite = true;
                break;
            }
            $validos[] = $linha;
        }
        return $validos;
    }

    private function opcao(array $atual, array $motorista, array $veiculo, ?array $ajudante, array $janela): array
    {
        $publico = static fn (?array $r): ?array => $r ? ['id'=>(int)$r['id'],'nome'=>$r['nome']] : null;
        $novo = ['motorista'=>$publico($motorista),'veiculo'=>$publico($veiculo),'ajudante'=>$publico($ajudante)];
        $mudou = static fn (string $chave): int => (int)(($atual[$chave]['id'] ?? null) !== ($novo[$chave]['id'] ?? null));
        return ['id'=>hash('sha256',$this->json(array_column(array_values(array_filter($novo)), 'id')))]
            + $novo + ['impacto'=>['motoristas'=>$mudou('motorista'),'veiculos'=>$mudou('veiculo'),
                'ajudantes'=>$mudou('ajudante'),'folgas'=>0,'minutos'=>0],
                'ocupacao'=>['inicio'=>$janela['inicio']->format('Y-m-d H:i:s'),'fim'=>$janela['fim']->format('Y-m-d H:i:s')]];
    }

    private function impedimentos(array $escala, DateTimeImmutable $agora): array
    {
        $saida = OcupacaoVeiculo::dataHora($escala['data_escala'] . ' ' . $escala['hora']);
        if (!$saida || (float)$escala['duracao'] <= 0) return ['Horário ou duração sem evidência de planejamento.'];
        if (!in_array($escala['status_escala'], ['Prevista','Confirmada','Extra Pendente','Alerta'], true)
            || $escala['situacao'] !== 'Ativa') return ['A viagem está fora do fluxo de replanejamento.'];
        $rota = $escala + ['horario_saida'=>$escala['hora'], 'duracao_estimada_hs'=>$escala['duracao']];
        if ($this->engine->impedimentoRepousoPlanejado($rota, $escala['data_escala'], (int)$escala['id_escala']) !== null) {
            return [JornadaPernoite::MENSAGEM_REPOUSO];
        }
        $inicioAtual = $saida->modify('-' . max(0, (int)$escala['tempo_carregamento_atual']) . ' minutes');
        if ($inicioAtual <= $agora || (int)$escala['atraso_minutos'] > 0 || $escala['registro_atraso'] !== null) {
            return ['Viagem com carregamento iniciado ou atraso próprio registrado. Use a trilha de execução.'];
        }
        return [];
    }

    private function recursosAtuais(array $escala): array
    {
        $retorno = [];
        foreach (['motorista','veiculo','ajudante'] as $tipo) {
            $retorno[$tipo] = $escala['nome_'.$tipo] === null
                ? null : ['id'=>(int)$escala['id_'.$tipo],'nome'=>$escala['nome_'.$tipo]];
        }
        return $retorno;
    }

    private function escala(int $id): array
    {
        $row = $this->linhas('SELECT e.id AS id_escala,e.id_rota,e.data_escala,e.status_escala,e.id_motorista,e.id_veiculo,e.id_ajudante,e.atraso_minutos,
                COALESCE(e.hora_saida_manual,e.hora_saida_snapshot) AS hora,
                COALESCE(e.duracao_manual,e.duracao_snapshot_hs) AS duracao,
                r.is_pernoite,r.is_restrito,r.grupo_exigido,r.situacao,
                m.nome AS nome_motorista,v.placa AS nome_veiculo,a.identificacao AS nome_ajudante,
                t.tempo_carregamento_minutos AS tempo_carregamento_atual,ar.id AS registro_atraso
            FROM escalas_mbescala e JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd=?
            LEFT JOIN motoristas_mbescala m ON m.id=e.id_motorista AND m.sigla_cd=r.sigla_cd
            LEFT JOIN veiculos_mbescala v ON v.id=e.id_veiculo AND v.sigla_cd=r.sigla_cd
            LEFT JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=r.sigla_cd
            LEFT JOIN ajudantes_mbescala a ON a.id=e.id_ajudante AND a.sigla_cd=r.sigla_cd
            LEFT JOIN atrasos_mbescala ar ON ar.id_escala=e.id
            WHERE e.id=? FOR UPDATE', [$this->cd,$id])[0] ?? null;
        if (!$row) throw new OutOfBoundsException('Viagem não encontrada neste CD.');
        return $row;
    }

    private function transacao(callable $operacao): array
    {
        return $this->engine->executarPlanejamentoSerializado(function () use ($operacao): array {
            $this->db->beginTransaction();
            try {
                $resultado = $operacao();
                $this->db->commit();
                return $resultado;
            } catch (Throwable $e) {
                if ($this->db->inTransaction()) $this->db->rollBack();
                throw $e;
            }
        });
    }

    private function validarPedido(int $id, string $evento): void
    {
        if ($id < 1 || !array_key_exists($evento, self::EVENTOS)) {
            throw new InvalidArgumentException('Informe a viagem e um evento de replanejamento válido.');
        }
    }

    private function linhas(string $sql, array $params): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function hashValido(mixed $valor): bool
    {
        return is_string($valor) && preg_match('/^[a-f0-9]{64}$/D', $valor) === 1;
    }

    private function json(array $dados): string
    {
        return json_encode($dados, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function resposta(array $opcao, bool $idempotente): array
    {
        return ['status'=>'sucesso','idempotente'=>$idempotente,'alternativa'=>$opcao];
    }
}
