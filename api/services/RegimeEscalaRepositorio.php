<?php
declare(strict_types=1);

require_once __DIR__ . '/CalendarioRegimeEscala.php';
require_once __DIR__ . '/AuditoriaRegimeV90.php';
require_once __DIR__ . '/OtimizacaoFolgasV91.php';
require_once __DIR__ . '/FolgasPlanejadasRepositorio.php';

final class RegimeEscalaRepositorio
{
    private const DIAS = ['Domingo', 'Segunda-feira', 'Terca-feira', 'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sabado'];

    public function __construct(private $conn, private string $siglaCd)
    {
    }

    /** A ausência total da nova tabela permite a instalação do código legado. */
    public function vigencias(bool $leituraAtual = false): ?array
    {
        $sql='SELECT id, vigente_desde, politica, ancora_cd, folgas_legado, motivo, criado_em';
        $sufixo=' FROM regime_vigencias_mbescala WHERE sigla_cd = ? ORDER BY vigente_desde'.($leituraAtual?' LOCK IN SHARE MODE':'');
        try {
            try {
                $consulta=$this->conn->prepare($sql.', calendario_versao'.$sufixo);
                $consulta->execute([$this->siglaCd]);
            } catch(PDOException $erro) {
                if($erro->getCode()!=='42S22')throw $erro;
                // Leitura do calendário legado continua possível antes da migração.
                $consulta=$this->conn->prepare($sql.$sufixo);
                $consulta->execute([$this->siglaCd]);
            }
            return $consulta->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $erro) {
            if ($erro->getCode() === '42S02') return null;
            throw $erro;
        }
    }

    public static function efetiva(array $vigencias, string $data): ?array
    {
        foreach (array_reverse($vigencias) as $regime) {
            if ($regime['vigente_desde'] <= $data) return $regime;
        }
        return null;
    }

    public function previsualizar(array $dados): array
    {
        return $this->avaliar($this->validar($dados), false);
    }

    public function publicar(array $dados, int $ator): array
    {
        $proposta = $this->validar($dados);
        if ($ator <= 0 || !is_string($dados['previsao'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D', $dados['previsao'])) {
            throw new InvalidArgumentException('Informe a prévia que foi explicitamente aprovada.');
        }
        $trava = 'MBEscala:plan:' . substr(hash('sha256', $this->siglaCd), 0, 40);
        $stmt = $this->conn->prepare('SELECT GET_LOCK(?, 5)');
        $stmt->execute([$trava]);
        if ((int) $stmt->fetchColumn() !== 1) throw new DomainException('Há outro planejamento em curso. Refaça a prévia.');
        try {
            $this->conn->beginTransaction();
            $resultado = $this->avaliar($proposta, true);
            if (!hash_equals($resultado['previsao'], $dados['previsao'])) {
                throw new DomainException('O cadastro, o planejamento ou a vigência mudou. Refaça a prévia.');
            }
            if (!$resultado['publicavel']) {
                throw new DomainException('Há dados ou vínculos a revisar antes de publicar o regime.');
            }
            if(($proposta['calendario_versao']??1)===2){
                $stmt=$this->conn->prepare('INSERT INTO regime_vigencias_mbescala (sigla_cd,vigente_desde,politica,ancora_cd,folgas_legado,motivo,id_usuario,calendario_versao) VALUES (?,?,?,?,?,?,?,2)');
            }else{
                $stmt=$this->conn->prepare('INSERT INTO regime_vigencias_mbescala (sigla_cd,vigente_desde,politica,ancora_cd,folgas_legado,motivo,id_usuario) VALUES (?,?,?,?,?,?,?)');
            }
            $stmt->execute([$this->siglaCd,$proposta['vigente_desde'],$proposta['politica'],$proposta['ancora_cd'],$resultado['folgas_legado'],$proposta['motivo'],$ator]);
            $resultado['id'] = (int) $this->conn->lastInsertId();
            $this->conn->commit();
            return $resultado;
        } finally {
            if ($this->conn->inTransaction()) $this->conn->rollBack();
            $stmt = $this->conn->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([$trava]);
        }
    }

    private function validar(array $dados): array
    {
        $hoje = new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo'));
        $inicio = CalendarioRegimeEscala::dataCivil($dados['vigente_desde'] ?? null);
        $ancora = CalendarioRegimeEscala::dataCivil($dados['ancora_cd'] ?? null);
        $politica = $dados['politica'] ?? null;
        $motivo = $dados['motivo'] ?? null;
        if ($inicio === null || $inicio->format('Y-m-d') <= $hoje->format('Y-m-d') || $inicio->format('Y') === '9999'
            || $ancora === null || $ancora > $inicio || ($politica==='5x2_rotativa' && $ancora != $inicio) || !in_array($politica, CalendarioRegimeEscala::POLITICAS, true)
            || !is_string($motivo) || trim($motivo) === '' || strlen(trim($motivo)) > 255) {
            throw new InvalidArgumentException('Informe política válida, início futuro, âncora até o início e motivo de até 255 bytes.');
        }
        if ($politica==='5x2_rotativa') {
            $coluna=$this->conn->query("SHOW COLUMNS FROM regime_vigencias_mbescala LIKE 'politica'")->fetch(PDO::FETCH_ASSOC);
            if (!$coluna || !str_contains((string)($coluna['Type']??''), "'5x2_rotativa'")) {
                throw new DomainException('O banco ainda não está preparado para o regime totalmente rotativo. Aplique a migração homologada.');
            }
        }
        $proposta=['vigente_desde'=>$inicio->format('Y-m-d'),'ancora_cd'=>$ancora->format('Y-m-d'),'politica'=>$politica,'motivo'=>trim($motivo)];
        if($politica==='5x2_fixa_rotativa'){
            $coluna=$this->conn->query("SHOW COLUMNS FROM regime_vigencias_mbescala LIKE 'calendario_versao'")->fetch(PDO::FETCH_ASSOC);
            if(!$coluna)throw new DomainException('Aplique a migração do calendário de folgas V93 antes de criar a nova vigência fixa + rotativa.');
            $proposta['calendario_versao']=2;
        }
        return $proposta;
    }

    private function avaliar(array $proposta, bool $travar): array
    {
        $leituraAtual = $travar ? ' LOCK IN SHARE MODE' : '';
        // A publicação usa a mesma trava por CD da geração e lê os motoristas
        // com o mesmo bloqueio de linha das operações manuais.
        $stmt = $this->conn->prepare('SELECT id, grupo, grupos_adicionais, status, dia_folga_semanal, folga_ref_data
            FROM motoristas_mbescala WHERE sigla_cd = ? ORDER BY id' . ($travar ? ' FOR UPDATE' : ''));
        $stmt->execute([$this->siglaCd]);
        $motoristas = (new FolgasPlanejadasRepositorio($this->conn, $this->siglaCd))->anexar($stmt->fetchAll(PDO::FETCH_ASSOC), $travar);

        $vigencias = $this->vigencias($travar);
        if ($vigencias === null) throw new DomainException('A tabela de vigências do CD ainda não foi instalada.');
        $ultima = $vigencias ? $vigencias[count($vigencias) - 1] : null;
        $inicio = $proposta['vigente_desde'];
        if ($ultima !== null && $ultima['vigente_desde'] >= $inicio) {
            throw new DomainException('A nova vigência deve começar após a última publicação.');
        }
        $stmt = $this->conn->prepare('SELECT folgas_por_semana FROM configuracoes_cd_mbescala WHERE sigla_cd = ?'
            . ($travar ? ' FOR UPDATE' : ''));
        $stmt->execute([$this->siglaCd]);
        $legado = $vigencias ? $vigencias[0]['folgas_legado'] : $stmt->fetchColumn();
        $legado = in_array((int) $legado, [1, 2], true) ? (int) $legado : null;

        $stmt = $this->conn->prepare("SELECT id, dia_semana, grupo_exigido, horario_saida, duracao_estimada_hs, is_restrito, is_pernoite FROM rotas_mbescala
            WHERE sigla_cd = ? AND situacao = 'Ativa' ORDER BY id" . $leituraAtual);
        $stmt->execute([$this->siglaCd]);
        $rotas = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $demanda = array_count_values(array_column(array_filter($rotas, static fn($r)=>!ClassificacaoRota::terceirizada($r)), 'dia_semana'));

        // Uma publicação desta etapa não recalcula repousos, ocupação e
        // acompanhamento das escalas existentes. Preserva todos os vínculos.
        $stmt = $this->conn->prepare("SELECT e.id
            FROM escalas_mbescala e
            LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            LEFT JOIN motoristas_mbescala m ON m.id = e.id_motorista
            WHERE (r.sigla_cd = ? OR (e.id_rota IS NULL AND m.sigla_cd = ?))
              AND e.status_escala <> 'Cancelada' AND e.id_motorista IS NOT NULL
              AND (e.data_escala >= ?
                OR DATE_ADD(TIMESTAMP(e.data_escala, COALESCE(e.hora_saida_manual, e.hora_saida_snapshot, r.horario_saida, '23:59:59')),
                    INTERVAL (ROUND(COALESCE(e.duracao_manual, e.duracao_snapshot_hs, r.duracao_estimada_hs, 0) * 3600)
                              + GREATEST(0, COALESCE(e.atraso_minutos, 0)) * 60) SECOND) > ?)
            ORDER BY e.id" . $leituraAtual);
        $stmt->execute([$this->siglaCd, $this->siglaCd, $inicio, $inicio . ' 00:00:00']);
        $vinculos = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $stmt = $this->conn->prepare('SELECT id FROM acompanhamentos_treinamento_mbescala WHERE sigla_cd = ? AND data >= ? ORDER BY id'
            . $leituraAtual);
        $stmt->execute([$this->siglaCd, $inicio]);
        $acompanhamentos = $stmt->fetchAll(PDO::FETCH_COLUMN);
        // A vigência não pode alterar a interpretação de uma escala já publicada.
        $stmt = $this->conn->prepare('SELECT id FROM escala_publicacoes_mbescala WHERE sigla_cd=? AND data_escala>=? ORDER BY id' . $leituraAtual);
        $stmt->execute([$this->siglaCd,$inicio]);
        $publicacoes = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $lotes=[];
        try {
            $stmt = $this->conn->prepare('SELECT data_escala FROM geracao_lotes_mbescala WHERE sigla_cd=? ORDER BY data_escala' . $leituraAtual);
            $stmt->execute([$this->siglaCd]);
            $lotes=$stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $e) { if ($e->getCode()!=='42S02') throw $e; }
        $auditoria=AuditoriaRegimeV90::simular($motoristas,$rotas,$vigencias,$legado,$proposta);
        // Otimização é apenas uma comparação da prévia. Não participa da publicação
        // de vigência nem muda o hash ou a configuração do calendário oficial.
        $otimizacao = null;
        if (!$travar && $proposta['politica']==='5x2_consecutiva') {
            try { $otimizacao=OtimizacaoFolgasV91::simular($motoristas,$rotas,$vigencias,$legado,$proposta,$auditoria); }
            catch (LogicException $e) {
                error_log('[MBEscala/V91] Comparação nominal indisponível: '.get_class($e));
                $otimizacao=['somente_leitura'=>true,'indisponivel'=>true];
            }
        }

        $disponiveis = array_filter($motoristas, static fn (array $m): bool => $m['status'] === 'Disponivel');
        $pendentes = count(array_filter($disponiveis, static fn (array $m): bool =>
            CalendarioRegimeEscala::estado($m, $inicio, $proposta, null) === 'dados_insuficientes'));
        $capacidade = array_filter($disponiveis, static fn (array $m): bool =>
            !in_array($m['grupo'], ['Inspecao', 'Treinamento Truck', 'Treinamento Carreta'], true));
        $primeiraData = CalendarioRegimeEscala::dataCivil($inicio);
        $dias = [];
        for ($i = 0; $i < 28; $i++) {
            $dia = $primeiraData->modify("+{$i} days");
            $data = $dia->format('Y-m-d');
            $contar = static fn (?array $regime): int => count(array_filter($capacidade, static fn (array $m): bool =>
                CalendarioRegimeEscala::estado($m, $data, $regime, $legado) === 'disponivel'));
            $dias[] = ['data' => $data, 'rotas_previstas' => $demanda[self::DIAS[(int) $dia->format('w')]] ?? 0,
                'antes' => $legado === null && $ultima === null ? null : $contar($ultima), 'proposta' => $contar($proposta)];
        }

        return ['sigla_cd' => $this->siglaCd, 'proposta' => $proposta, 'folgas_legado' => $legado,
            'cadastros_pendentes' => $pendentes, 'escalas_vinculadas' => count($vinculos), 'acompanhamentos_vinculados' => count($acompanhamentos),
            'publicavel' => $pendentes === 0 && !$vinculos && !$acompanhamentos && !$publicacoes && !$lotes
                && $auditoria['avisos']['motoristas_com_dados_insuficientes']===0 && $auditoria['avisos']['ciclos_com_menos_folgas']===0,
            'publicacoes_vinculadas'=>count($publicacoes), 'lotes_ativos'=>count($lotes), 'auditoria_35_dias'=>$auditoria, 'otimizacao_5x2'=>$otimizacao, 'dias' => $dias,
            'previsao' => hash('sha256', json_encode([$this->siglaCd, $proposta, $vigencias, $legado,
                $motoristas, $rotas, $vinculos, $acompanhamentos,$publicacoes,$lotes], JSON_THROW_ON_ERROR))];
    }
}
