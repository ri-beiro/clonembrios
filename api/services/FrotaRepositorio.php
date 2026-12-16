<?php

require_once __DIR__ . '/OcupacaoVeiculo.php';

final class FrotaRepositorio
{
    public const COMPATIBILIDADE_FISICA = 'UNKNOWN';
    public function __construct(private $db, private string $cd) {}

    public function veiculos(array $filtros, bool $paginar, bool $rotas = true): array
    {
        $join = ' FROM veiculos_mbescala v LEFT JOIN tipos_veiculo_mbescala t
                  ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd';
        $where = ' WHERE v.sigla_cd=?';
        $params = [$this->cd];
        if (isset($filtros['id'])) {
            $where .= ' AND v.id=?';
            $params[] = self::inteiro($filtros['id'], 'Veículo inválido.');
        }
        $busca = $filtros['busca'] ?? '';
        if (!is_string($busca) || strlen($busca) > 120) {
            throw new InvalidArgumentException('Busca de veículo inválida.');
        }
        if (trim($busca) !== '') {
            $where .= " AND (LOCATE(?, v.placa)>0 OR LOCATE(?, COALESCE(t.descricao, ''))>0)";
            array_push($params, trim($busca), trim($busca));
        }
        $status = $filtros['status'] ?? '';
        if ($status !== '') {
            if (!in_array($status, ['Disponivel', 'Manutencao', 'Inativo'], true)) {
                throw new InvalidArgumentException('Situação de veículo inválida.');
            }
            $where .= ' AND v.status=?';
            $params[] = $status;
        }
        $sql = 'SELECT v.*, t.descricao AS tipo_descricao, t.tempo_setup_minutos, t.tempo_carregamento_minutos'
            . $join . $where . ' ORDER BY v.placa, v.id';
        if ($paginar) {
            $pagina = self::inteiro($filtros['pagina'] ?? 1, 'Página inválida.');
            $limite = self::inteiro($filtros['limite'] ?? 25, 'Limite inválido.', 100);
            $contagem = $this->db->prepare('SELECT COUNT(*)' . $join . $where);
            $contagem->execute($params);
            $total = (int)$contagem->fetchColumn();
            $pagina = min($pagina, max(1, (int)ceil($total / $limite)));
            $sql .= ' LIMIT ? OFFSET ?';
        }
        $stmt = $this->db->prepare($sql);
        foreach ($params as $i => $param) $stmt->bindValue($i + 1, $param);
        if ($paginar) {
            $stmt->bindValue(count($params) + 1, $limite, PDO::PARAM_INT);
            $stmt->bindValue(count($params) + 2, ($pagina - 1) * $limite, PDO::PARAM_INT);
        }
        $stmt->execute();
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rotas && $items) $items = $this->carregarRotasVeiculos($items);
        return $paginar ? compact('items', 'total', 'pagina', 'limite') : $items;
    }

    private function carregarRotasVeiculos(array $items): array
    {
        $ids = array_column($items, 'id');
        $marcadores = self::marcadores($ids);
        $stmt = $this->db->prepare("SELECT vr.id_veiculo, vr.id_rota, vr.prioridade
            FROM veiculo_rotas_mbescala vr
            JOIN rotas_mbescala r ON r.id=vr.id_rota AND r.sigla_cd=?
            WHERE vr.id_veiculo IN ($marcadores)
            ORDER BY vr.id_veiculo, vr.id_rota");
        $stmt->execute([$this->cd, ...$ids]);
        $porVeiculo = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rota) {
            $porVeiculo[$rota['id_veiculo']]['rotas_permitidas'][] = $rota['id_rota'];
            $tipo = $rota['prioridade'] === 'Primaria' ? 'rotas_primarias' : 'rotas_secundarias';
            $porVeiculo[$rota['id_veiculo']][$tipo][] = $rota['id_rota'];
        }
        $vazio = ['rotas_permitidas'=>[], 'rotas_primarias'=>[], 'rotas_secundarias'=>[]];
        return array_map(static fn(array $v): array => $v + ($porVeiculo[$v['id']] ?? []) + $vazio, $items);
    }

    /** Lista de compatibilidade do endpoint de alocação, com os IDs antigos da projeção. */
    public function alocacoesDia(string $data): array
    {
        $stmt = $this->db->prepare("SELECT av.*, m.id AS id_motorista, r.id AS id_rota, e.data_escala,
                m.nome AS motorista_nome, v.placa AS veiculo_placa, r.cor AS cor_rota
            FROM alocacoes_veiculo_mbescala av
            JOIN escalas_mbescala e ON e.id=av.id_escala
            JOIN veiculos_mbescala v ON v.id=av.id_veiculo AND v.sigla_cd=?
            LEFT JOIN " . ProgramacaoFrota::malha($this->pdo()) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd=v.sigla_cd
            LEFT JOIN motoristas_mbescala m ON m.id=e.id_motorista AND m.sigla_cd=v.sigla_cd
            WHERE av.data_alocacao=? AND (r.id IS NOT NULL OR (e.id_rota IS NULL AND m.id IS NOT NULL))
              AND (e.id_motorista IS NULL OR m.id IS NOT NULL)
              AND (av.status<>'Alocado' OR e.id_veiculo=av.id_veiculo)
            ORDER BY av.hora_saida_planejada, av.id");
        $stmt->execute([$this->cd, $data]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function ocupacoes(array $ids, string $inicio, string $fim, bool $historico): array
    {
        if (!$ids) return [];
        $marcadores = self::marcadores($ids);
        $ocupInicio = OcupacaoVeiculo::inicioSql($this->pdo(), true);
        $ocupFim = OcupacaoVeiculo::fimSql($this->pdo(), true);
        $canceladas = $historico ? " OR (e.status_escala='Cancelada' AND e.data_escala>=DATE(?) AND e.data_escala<DATE(?))" : '';
        $stmt = $this->db->prepare($this->escalaSelect() . ", $ocupInicio AS ocupacao_inicio, $ocupFim AS ocupacao_fim
            FROM escalas_mbescala e
            JOIN veiculos_mbescala v ON v.id=e.id_veiculo AND v.sigla_cd=?
            LEFT JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
            LEFT JOIN " . ProgramacaoFrota::malha($this->pdo()) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd=v.sigla_cd
            LEFT JOIN motoristas_mbescala m ON m.id=e.id_motorista AND m.sigla_cd=v.sigla_cd
            LEFT JOIN ajudantes_mbescala aj ON aj.id=e.id_ajudante AND aj.sigla_cd=v.sigla_cd
            LEFT JOIN atrasos_mbescala ar ON ar.id_escala=e.id
            WHERE e.id_veiculo IN ($marcadores)
              AND (r.id IS NOT NULL OR (e.id_rota IS NULL AND m.id IS NOT NULL))
              AND (e.id_motorista IS NULL OR m.id IS NOT NULL)
              AND (e.id_ajudante IS NULL OR aj.id IS NOT NULL)
              AND ((COALESCE(e.status_escala,'Prevista')<>'Cancelada' AND $ocupInicio<? AND $ocupFim>?) $canceladas)
            ORDER BY e.id_veiculo, ocupacao_inicio, e.id");
        $stmt->execute($historico ? [$this->cd, ...$ids, $fim, $inicio, $inicio, $fim] : [$this->cd, ...$ids, $fim, $inicio]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function pendencias(string $inicio, string $fim, int $pagina): array
    {
        $limite = 100;
        $from = " FROM escalas_mbescala e
            JOIN " . ProgramacaoFrota::malha($this->pdo()) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd=?
            LEFT JOIN motoristas_mbescala m ON m.id=e.id_motorista AND m.sigla_cd=r.sigla_cd
            LEFT JOIN ajudantes_mbescala aj ON aj.id=e.id_ajudante AND aj.sigla_cd=r.sigla_cd
            LEFT JOIN veiculos_mbescala v ON v.id=e.id_veiculo AND v.sigla_cd=r.sigla_cd
            LEFT JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=r.sigla_cd
            WHERE e.id_veiculo IS NULL AND COALESCE(e.status_escala,'Prevista')<>'Cancelada'
              AND NOT " . ProgramacaoFrota::foraSql($this->pdo()) . "
              AND UPPER(TRIM(COALESCE(r.grupo_exigido, ''))) <> 'MOD-AVI-FT'
              AND e.data_escala>=? AND e.data_escala<=?
              AND (e.id_motorista IS NULL OR m.id IS NOT NULL)
              AND (e.id_ajudante IS NULL OR aj.id IS NOT NULL)";
        $contagem = $this->db->prepare('SELECT COUNT(*)' . $from);
        $contagem->execute([$this->cd, $inicio, $fim]);
        $total = (int)$contagem->fetchColumn();
        $pagina = min($pagina, max(1, (int)ceil($total / $limite)));
        $stmt = $this->db->prepare($this->escalaSelect() . $from . ' ORDER BY e.data_escala, horario_saida, e.id LIMIT ? OFFSET ?');
        $stmt->bindValue(1, $this->cd);
        $stmt->bindValue(2, $inicio);
        $stmt->bindValue(3, $fim);
        $stmt->bindValue(4, $limite, PDO::PARAM_INT);
        $stmt->bindValue(5, ($pagina - 1) * $limite, PDO::PARAM_INT);
        $stmt->execute();
        return ['pendencias'=>$stmt->fetchAll(PDO::FETCH_ASSOC), 'total_pendencias'=>$total,
            'pagina_pendencias'=>$pagina, 'limite_pendencias'=>$limite];
    }

    private function pdo(): ?PDO
    {
        return $this->db instanceof PDO ? $this->db : null;
    }

    /** Horários da FROTA: a definitiva diária tem prioridade (ProgramacaoFrota). */
    private function escalaSelect(): string
    {
        return 'SELECT e.id, e.data_escala, e.status_escala, r.id AS id_rota,
            COALESCE(e.hora_saida_snapshot, r.horario_saida) AS horario_saida,
            COALESCE(e.duracao_snapshot_hs, r.duracao_estimada_hs) AS duracao_estimada_hs,
            ' . ProgramacaoFrota::colunas($this->pdo()) . ', e.atraso_minutos,
            ' . ProgramacaoFrota::foraSql($this->pdo()) . ' AS fora_definitiva,
            ' . ProgramacaoFrota::somenteFrotaSql($this->pdo(), 'e') . ' AS somente_frota,
            r.cor AS cor_rota, r.is_restrito, r.is_pernoite,
            m.id AS id_motorista_db, m.nome AS motorista_nome,
            aj.id AS id_ajudante, aj.identificacao AS ajudante_identificacao,
            v.id AS id_veiculo_db, v.placa AS veiculo_placa,
            t.tempo_setup_minutos AS veiculo_setup, t.tempo_carregamento_minutos AS veiculo_carregamento';
    }

    public function paradas(array $ids, string $inicio, string $fim): array
    {
        if (!$ids) return [];
        $marcadores = self::marcadores($ids);
        $stmt = $this->db->prepare("SELECT p.* FROM veiculos_paradas_mbescala p
            JOIN veiculos_mbescala v ON v.id=p.id_veiculo AND v.sigla_cd=?
            WHERE p.id_veiculo IN ($marcadores) AND p.data_inicio<? AND p.data_fim>?
            ORDER BY p.data_inicio, p.id");
        $stmt->execute([$this->cd, ...$ids, $fim, $inicio]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** O chamador deve manter o lock do veículo enquanto identifica impactos e grava. */
    public function impactos(int $idVeiculo, string $inicio, ?string $fim = null): array
    {
        $ocupInicio = OcupacaoVeiculo::inicioSql($this->pdo(), true);
        $ocupFim = OcupacaoVeiculo::fimSql($this->pdo(), true);
        $stmt = $this->db->prepare("SELECT e.id, e.id_rota, e.data_escala,
                $ocupInicio AS inicio, $ocupFim AS fim,
                ((e.id_rota IS NOT NULL AND r.id IS NULL) OR (e.id_motorista IS NOT NULL AND m.id IS NULL)
                    OR (e.id_ajudante IS NOT NULL AND aj.id IS NULL) OR t.id IS NULL
                    OR $ocupFim IS NULL OR $ocupInicio IS NULL) AS inconsistente
            FROM escalas_mbescala e
            JOIN veiculos_mbescala v ON v.id=e.id_veiculo AND v.sigla_cd=?
            LEFT JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
            LEFT JOIN " . ProgramacaoFrota::malha($this->pdo()) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd=v.sigla_cd
            LEFT JOIN motoristas_mbescala m ON m.id=e.id_motorista AND m.sigla_cd=v.sigla_cd
            LEFT JOIN ajudantes_mbescala aj ON aj.id=e.id_ajudante AND aj.sigla_cd=v.sigla_cd
            LEFT JOIN atrasos_mbescala ar ON ar.id_escala=e.id
            WHERE e.id_veiculo=? AND COALESCE(e.status_escala,'Prevista')<>'Cancelada'
              AND ($ocupFim>? OR $ocupFim IS NULL)" . ($fim !== null ? " AND ($ocupInicio<? OR $ocupInicio IS NULL)" : '') . "
            ORDER BY inicio, e.id FOR UPDATE");
        $stmt->execute($fim === null ? [$this->cd, $idVeiculo, $inicio] : [$this->cd, $idVeiculo, $inicio, $fim]);
        $afetadas = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ocupa) {
            if ($ocupa['inconsistente']) {
                throw new DomainException('Existe um vínculo inconsistente no veículo. Regularize o cadastro antes de prosseguir.');
            }
            unset($ocupa['inconsistente']);
            $afetadas[] = $ocupa;
        }
        return $afetadas;
    }

    public static function conflitos(array $escalas, array $paradas, array $veiculos): array
    {
        $porVeiculo = [];
        foreach ($paradas as $p) $porVeiculo[$p['id_veiculo']][] = $p;
        $situacoes = array_column($veiculos, 'status', 'id');
        $ultimas = [];
        $conflitos = [];
        $agora = date('Y-m-d H:i:s');
        foreach ($escalas as $escala) {
            $id = $escala['id_veiculo_db'];
            $inicio = $escala['ocupacao_inicio'];
            $fim = $escala['ocupacao_fim'];
            $ultima = $ultimas[$id] ?? null;
            if ($ultima && $ultima['ocupacao_fim'] > $inicio) {
                $conflitos[] = ['tipo'=>'sobreposicao', 'id_veiculo'=>$id,
                    'id_escala'=>$escala['id'], 'id_escala_conflitante'=>$ultima['id']];
            }
            if (!$ultima || $ultima['ocupacao_fim'] < $fim) $ultimas[$id] = $escala;
            foreach ($porVeiculo[$id] ?? [] as $parada) {
                if ($parada['data_inicio'] >= $fim) break;
                if ($parada['data_fim'] > $inicio) {
                    $conflitos[] = ['tipo'=>'parada', 'id_veiculo'=>$id,
                        'id_escala'=>$escala['id'], 'id_parada'=>$parada['id']];
                }
            }
            if ($fim > $agora && ($situacoes[$id] ?? null) !== 'Disponivel') {
                $conflitos[] = ['tipo'=>'situacao', 'id_veiculo'=>$id, 'id_escala'=>$escala['id']];
            }
        }
        return $conflitos;
    }

    public function auditar(int $veiculo, string $acao, ?array $anterior, ?array $posterior, ?string $motivo, ?int $parada = null): void
    {
        $stmt = $this->db->prepare('INSERT INTO frota_auditoria_mbescala
            (id_veiculo, sigla_cd, id_parada, id_usuario, username, acao, anterior, posterior, motivo, registrado_em)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$veiculo, $this->cd, $parada, $_SESSION['user_id'] ?? null, $_SESSION['username'] ?? 'sistema',
            $acao, $anterior === null ? null : json_encode($anterior, JSON_THROW_ON_ERROR),
            $posterior === null ? null : json_encode($posterior, JSON_THROW_ON_ERROR), $motivo, date('Y-m-d H:i:s')]);
    }

    public function candidatos(int $escala, bool $comTempos = false): ?array
    {
        $sql = "SELECT e.id, e.data_escala, e.id_rota, e.status_escala, e.id_veiculo AS id_veiculo_db,
                atual.placa AS veiculo_placa, m.nome AS motorista_nome,
                " . ProgramacaoFrota::colunas($this->pdo()) . ",e.hora_saida_snapshot,e.duracao_snapshot_hs,
                r.is_pernoite,r.horario_saida,r.duracao_estimada_hs
            FROM escalas_mbescala e
            JOIN " . ProgramacaoFrota::malha($this->pdo()) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd=?
            LEFT JOIN motoristas_mbescala m ON m.id=e.id_motorista AND m.sigla_cd=r.sigla_cd
            LEFT JOIN veiculos_mbescala atual ON atual.id=e.id_veiculo AND atual.sigla_cd=r.sigla_cd
            WHERE e.id=? AND (e.id_veiculo IS NULL OR atual.id IS NOT NULL)";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$this->cd, $escala]);
        $dados = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$dados) return null;
        $dados = array_intersect_key($dados, array_flip(['id','data_escala','id_rota','status_escala','id_veiculo_db','veiculo_placa','motorista_nome']));
        $resultado = ['escala'=>$dados, 'compatibilidade_fisica'=>self::COMPATIBILIDADE_FISICA];
        $stmt = $this->db->prepare("SELECT v.id, v.placa, t.descricao AS tipo_descricao, vr.prioridade, v.status,
                t.tempo_carregamento_minutos, t.tempo_setup_minutos
            FROM veiculo_rotas_mbescala vr
            JOIN veiculos_mbescala v ON v.id=vr.id_veiculo AND v.sigla_cd=?
            JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
            WHERE vr.id_rota=? ORDER BY (vr.prioridade='Primaria') DESC, v.placa, v.id");
        $stmt->execute([$this->cd, $dados['id_rota']]);
        $habilitados = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $disponiveis = [];
        foreach ($habilitados as $veiculo) {
            if ($veiculo['status'] === 'Disponivel') {
                unset($veiculo['status']);
                if (!$comTempos) unset($veiculo['tempo_carregamento_minutos'],$veiculo['tempo_setup_minutos']);
                $disponiveis[] = $veiculo;
            }
        }
        $diagnostico = !$habilitados ? ['codigo'=>'SEM_VINCULO_FROTA', 'msg'=>'Nenhum veículo habilitado para esta rota neste CD.']
            : (!$disponiveis ? ['codigo'=>'FROTA_SEM_DISPONIVEIS', 'msg'=>'Nenhum veículo habilitado disponível neste CD.'] : []);
        return $resultado + ['veiculos'=>$disponiveis, 'habilitados'=>count($habilitados)] + $diagnostico;
    }

    /** Intervalo civil da semana, domingo a sábado, inclusive. */
    public static function semanaDe(string $dia): array
    {
        $d = OcupacaoVeiculo::dataHora($dia . ' 00:00:00');
        if (!$d) throw new InvalidArgumentException('Data inválida para utilização da frota.');
        $ini = $d->modify('-' . $d->format('w') . ' days');
        return [$ini->format('Y-m-d'),$ini->modify('+6 days')->format('Y-m-d')];
    }

    /** Soma a ocupação física dentro da semana, inclusive reservas entre dias. */
    public static function somarUso(array &$uso,int $id,DateTimeImmutable $a,DateTimeImmutable $b,string $inicio,string $fim): void
    {
        $ini = OcupacaoVeiculo::dataHora($inicio . ' 00:00:00');
        $final = OcupacaoVeiculo::dataHora($fim . ' 00:00:00')->modify('+1 day');
        $seg = max(0,min($b->getTimestamp(),$final->getTimestamp())-max($a->getTimestamp(),$ini->getTimestamp()));
        $uso[$id] = ($uso[$id] ?? 0) + $seg;
    }

    /** Uma leitura atual por lote; usa a mesma janela do validador físico. */
    public function utilizacaoSemana(string $inicio,string $fim): array
    {
        if (!$this->db->inTransaction()) throw new LogicException('Utilização exige transação ativa.');
        $a = OcupacaoVeiculo::inicioSql($this->pdo(), true); $b = OcupacaoVeiculo::fimSql($this->pdo(), true);
        $final = OcupacaoVeiculo::dataHora($fim . ' 00:00:00')->modify('+1 day')->format('Y-m-d H:i:s');
        $stmt = $this->db->prepare("SELECT e.id_veiculo,$a AS uso_inicio,$b AS uso_fim
            FROM escalas_mbescala e JOIN veiculos_mbescala v ON v.id=e.id_veiculo AND v.sigla_cd=?
            JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
            LEFT JOIN " . ProgramacaoFrota::malha($this->pdo()) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            WHERE e.status_escala<>'Cancelada' AND $a < ? AND $b > ? FOR UPDATE");
        $stmt->execute([$this->cd,$final,$inicio . ' 00:00:00']);
        $uso = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ini = OcupacaoVeiculo::dataHora($row['uso_inicio']); $end = OcupacaoVeiculo::dataHora($row['uso_fim']);
            if ($ini && $end) self::somarUso($uso,(int)$row['id_veiculo'],$ini,$end,$inicio,$fim);
        }
        return $uso;
    }

    /** Preservação explícita (malha), prioridade cadastrada, menor ocupação, desempate estável. */
    public static function ordenarCandidatos(array $candidatos,array $uso,?int $anterior=null): array
    {
        $rank = static fn($p) => match ($p) {'Primaria'=>0,'Secundaria'=>1,default=>2};
        usort($candidatos,static function($a,$b) use($uso,$anterior,$rank) {
            $ia=(int)$a['id']; $ib=(int)$b['id'];
            return [($ia===$anterior?0:1),$rank($a['prioridade']??null),$uso[$ia]??0,$a['placa']??'',$ia]
                <=> [($ib===$anterior?0:1),$rank($b['prioridade']??null),$uso[$ib]??0,$b['placa']??'',$ib];
        });
        return $candidatos;
    }

    /** Exclui conflitos conhecidos em conjunto, usando a mesma janela do motor.
     * Não é uma autorização: toda placa restante passa pela validação completa.
     * Não limita por data civil, para abranger preparação, atrasos e virada de dia.
     */
    public function ocupadosCandidatos(array $escala, array $candidatos, array $reservas): array
    {
        if (!$this->db->inTransaction()) throw new LogicException('Pré-filtro exige transação ativa.');
        $grupos = $ocupados = [];
        foreach ($candidatos as $c) {
            if (!isset($c['tempo_carregamento_minutos'],$c['tempo_setup_minutos'])) continue;
            $id = (int)$c['id'];
            try {
                $janela = OcupacaoVeiculo::intervalo($escala['data_escala'], $escala['hora'], (float)$escala['duracao'],
                    (int)$escala['atraso_minutos'], (int)$c['tempo_carregamento_minutos'], (int)$c['tempo_setup_minutos']);
            } catch (InvalidArgumentException) { continue; } // motor dará a rejeição oficial
            $a = $janela['inicio']->format('Y-m-d H:i:s');
            $b = $janela['fim']->format('Y-m-d H:i:s');
            foreach ($reservas[$id] ?? [] as $p) {
                if ($a < $p['fim_ocupacao'] && $b > $p['inicio_ocupacao']) {
                    $ocupados[$id] = 'Veículo reservado para outra proposta no mesmo intervalo.';
                    continue 2;
                }
            }
            $chave = $a . '|' . $b;
            $grupos[$chave]['a'] = $a; $grupos[$chave]['b'] = $b; $grupos[$chave]['ids'][] = $id;
        }
        foreach ($grupos as $g) {
            // Um ou dois candidatos custam menos se avaliados diretamente.
            if (count($g['ids']) < 3) continue;
            $ids = $g['ids']; $in = self::marcadores($ids);
            $stmt = $this->db->prepare("SELECT p.id_veiculo FROM veiculos_paradas_mbescala p
                JOIN veiculos_mbescala v ON v.id=p.id_veiculo AND v.sigla_cd=?
                WHERE p.id_veiculo IN ($in) AND p.data_inicio < ? AND p.data_fim > ? FOR UPDATE");
            $stmt->execute([$this->cd,...$ids,$g['b'],$g['a']]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $ocupados[(int)$id] = 'Veículo com parada no intervalo.';
            $inicioSql = OcupacaoVeiculo::inicioSql($this->pdo(), true);
            $fimSql = OcupacaoVeiculo::fimSql($this->pdo(), true);
            $stmt = $this->db->prepare("SELECT e.id_veiculo FROM escalas_mbescala e
                LEFT JOIN " . ProgramacaoFrota::malha($this->pdo()) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
                JOIN veiculos_mbescala v ON e.id_veiculo=v.id AND v.sigla_cd=?
                JOIN tipos_veiculo_mbescala t ON v.id_tipo_veiculo=t.id AND t.sigla_cd=v.sigla_cd
                LEFT JOIN atrasos_mbescala ar ON ar.id_escala=e.id
                WHERE e.id_veiculo IN ($in) AND e.id<>? AND e.status_escala<>'Cancelada'
                  AND $inicioSql < ? AND $fimSql > ? FOR UPDATE");
            $stmt->execute([$this->cd,...$ids,(int)$escala['id'],$g['b'],$g['a']]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $ocupados[(int)$id] = 'Veículo com conflito de ocupação no intervalo.';
        }
        return $ocupados;
    }

    public function trilhaEscala(int $idEscala, int $idVeiculo): ?array
    {
        $stmt = $this->db->prepare("SELECT e.id FROM escalas_mbescala e
            JOIN veiculos_mbescala v ON v.id=? AND v.sigla_cd=?
            LEFT JOIN " . ProgramacaoFrota::malha($this->pdo()) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd=v.sigla_cd
            LEFT JOIN motoristas_mbescala m ON m.id=e.id_motorista AND m.sigla_cd=v.sigla_cd
            WHERE e.id=? AND (r.id IS NOT NULL OR (e.id_rota IS NULL AND m.id IS NOT NULL))
              AND (e.id_veiculo=v.id OR EXISTS (SELECT 1 FROM escalas_auditoria_mbescala ea
                WHERE ea.id_escala=e.id AND (ea.id_veiculo_de=v.id OR ea.id_veiculo_para=v.id)))");
        $stmt->execute([$idVeiculo, $this->cd, $idEscala]);
        if (!$stmt->fetchColumn()) return null;
        $stmt = $this->db->prepare("SELECT ea.id, ea.acao, ea.timestamp, ea.username, ea.motivo,
                vd.placa AS veiculo_de_placa, vp.placa AS veiculo_para_placa
            FROM escalas_auditoria_mbescala ea
            LEFT JOIN veiculos_mbescala vd ON vd.id=ea.id_veiculo_de AND vd.sigla_cd=?
            LEFT JOIN veiculos_mbescala vp ON vp.id=ea.id_veiculo_para AND vp.sigla_cd=?
            WHERE ea.id_escala=? AND (ea.id_veiculo_de=? OR ea.id_veiculo_para=?)
            ORDER BY ea.timestamp DESC, ea.id DESC");
        $stmt->execute([$this->cd, $this->cd, $idEscala, $idVeiculo, $idVeiculo]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function historicoComplementar(array $ids, string $inicio, string $fim): array
    {
        if (!$ids) return ['uso'=>[], 'eventos'=>[], 'trocas'=>[]];
        $marcadores = self::marcadores($ids);
        $usoStmt = $this->db->prepare("SELECT h.id_veiculo, COUNT(*) AS registros_uso,
                COUNT(h.id_escala) AS registros_medidos, COUNT(*)-COUNT(h.id_escala) AS registros_legados,
                SUM(h.km_acumulado) AS km_total, SUM(h.tempo_motor_minutos) AS minutos_motor,
                SUM(h.consumo_combustivel) AS consumo_registrado,
                SUM(CASE WHEN h.id_escala IS NOT NULL THEN h.km_acumulado END) AS km_medidos,
                SUM(CASE WHEN h.id_escala IS NOT NULL THEN h.tempo_motor_minutos END) AS minutos_motor_medidos,
                SUM(CASE WHEN h.id_escala IS NOT NULL THEN h.consumo_combustivel END) AS consumo_medido
            FROM veiculo_historico_uso_mbescala h
            JOIN veiculos_mbescala v ON v.id=h.id_veiculo AND v.sigla_cd=?
            WHERE h.id_veiculo IN ($marcadores) AND h.data_uso>=DATE(?) AND h.data_uso<DATE(?)
            GROUP BY h.id_veiculo");
        $eventoStmt = $this->db->prepare("SELECT fa.id, fa.id_veiculo, fa.id_parada, fa.acao, fa.motivo,
                fa.registrado_em, fa.username, fa.anterior, fa.posterior
            FROM frota_auditoria_mbescala fa
            JOIN veiculos_mbescala v ON v.id=fa.id_veiculo AND v.sigla_cd=fa.sigla_cd
            WHERE fa.sigla_cd=? AND fa.id_veiculo IN ($marcadores) AND fa.registrado_em>=? AND fa.registrado_em<?
            ORDER BY fa.registrado_em DESC, fa.id DESC");
        $trocaStmt = $this->db->prepare("SELECT ea.id, ea.id_escala, ea.acao, ea.timestamp, e.data_escala, r.id AS id_rota,
                vd.id AS id_veiculo_de, vp.id AS id_veiculo_para, vd.placa AS veiculo_de_placa, vp.placa AS veiculo_para_placa
            FROM escalas_auditoria_mbescala ea
            JOIN escalas_mbescala e ON e.id=ea.id_escala
            LEFT JOIN " . ProgramacaoFrota::malha($this->pdo()) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd=?
            LEFT JOIN motoristas_mbescala m ON m.id=e.id_motorista AND m.sigla_cd=?
            LEFT JOIN veiculos_mbescala vd ON vd.id=ea.id_veiculo_de AND vd.sigla_cd=?
            LEFT JOIN veiculos_mbescala vp ON vp.id=ea.id_veiculo_para AND vp.sigla_cd=?
            WHERE (r.id IS NOT NULL OR (e.id_rota IS NULL AND m.id IS NOT NULL))
              AND (vd.id IN ($marcadores) OR vp.id IN ($marcadores))
              AND ea.acao IN ('alocou_veiculo','trocou_veiculo','desalocou_veiculo')
              AND ea.timestamp>=? AND ea.timestamp<?
            ORDER BY ea.timestamp DESC, ea.id DESC");
        $usoStmt->execute([$this->cd, ...$ids, $inicio, $fim]);
        $eventoStmt->execute([$this->cd, ...$ids, $inicio, $fim]);
        $trocaStmt->execute([$this->cd, $this->cd, $this->cd, $this->cd, ...$ids, ...$ids, $inicio, $fim]);
        return ['uso'=>$usoStmt->fetchAll(PDO::FETCH_ASSOC), 'eventos'=>$eventoStmt->fetchAll(PDO::FETCH_ASSOC),
            'trocas'=>$trocaStmt->fetchAll(PDO::FETCH_ASSOC)];
    }

    public static function inteiro(mixed $valor, string $msg, int $max = 2147483647): int
    {
        $id = filter_var($valor, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>$max]]);
        if ((!is_int($valor) && !is_string($valor)) || $id === false) throw new InvalidArgumentException($msg);
        return $id;
    }

    private static function marcadores(array $ids): string
    {
        return implode(',', array_fill(0, count($ids), '?'));
    }
}
