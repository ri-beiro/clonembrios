<?php
declare(strict_types=1);

/** Diário de observações da execução e seleção conservadora da projeção operacional. */
final class ExecucaoTemporal
{
    public const FUSO = 'America/Sao_Paulo';
    private const TABELA = 'execucao_temporal_eventos_mbescala';
    private static ?WeakMap $tabelas = null;

    public function __construct(private readonly PDO $db, private readonly string $cd)
    {
    }

    public static function disponivel(PDO $db): bool
    {
        self::$tabelas ??= new WeakMap();
        if (!isset(self::$tabelas[$db])) {
            $stmt = $db->prepare('SELECT 1 FROM information_schema.TABLES
                WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME=?');
            $stmt->execute([self::TABELA]);
            self::$tabelas[$db] = $stmt->fetchColumn() !== false;
        }
        return self::$tabelas[$db];
    }

    public static function agora(): DateTimeImmutable
    {
        return new DateTimeImmutable('now',new DateTimeZone(self::FUSO));
    }

    private static function instante(string $texto): ?DateTimeImmutable
    {
        if (str_contains($texto,'T') && preg_match('/(?:Z|[+-]\d{2}:\d{2})$/D',$texto)) {
            $iso = str_ends_with($texto,'Z') ? substr($texto,0,-1).'+00:00' : $texto;
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP',$iso);
            return $dt && $dt->format('Y-m-d\TH:i:sP') === $iso
                ? $dt->setTimezone(new DateTimeZone(self::FUSO)) : null;
        }
        foreach (['Y-m-d H:i:s','Y-m-d\TH:i:s','Y-m-d H:i','Y-m-d\TH:i'] as $formato) {
            $dt = DateTimeImmutable::createFromFormat('!'.$formato,$texto,new DateTimeZone(self::FUSO));
            if ($dt && $dt->format($formato) === $texto && $dt->format('Y') >= '1000') return $dt;
        }
        return null;
    }

    private static function informado(mixed $valor, DateTimeImmutable $diaReferencia, ?DateTimeImmutable $inicio=null): array
    {
        if ($valor === null || $valor === '') return [null,null];
        if (!is_string($valor)) throw new InvalidArgumentException('Informe data e hora de execução válidas.');
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D',$valor)) {
            $instante = self::instante($diaReferencia->format('Y-m-d') . ' ' . $valor);
            if ($inicio !== null && $instante < $inicio) $instante = $instante->modify('+1 day');
            return [$instante,strlen($valor) === 5 ? 'minuto_data_associada' : 'segundo_data_associada'];
        }
        $instante = self::instante($valor);
        if ($instante === null) throw new InvalidArgumentException('Informe data e hora de execução válidas.');
        return [$instante,strlen($valor) === 16 ? 'minuto' : 'segundo'];
    }

    private static function local(?DateTimeImmutable $hora): ?string
    {
        return $hora?->setTimezone(new DateTimeZone(self::FUSO))->format('Y-m-d H:i:s');
    }

    private static function utc(?DateTimeImmutable $hora): ?string
    {
        return $hora?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function doUtc(?string $hora): ?string
    {
        return $hora === null ? null : self::local(new DateTimeImmutable($hora,new DateTimeZone('UTC')));
    }

    public function registrar(array $escala, array $entrada, int $minutos, ?string $motivo, ?int $ator): array
    {
        if (!$this->db->inTransaction()) throw new LogicException('Execução temporal requer transação.');
        $id = (int)$escala['id'];
        $partida = self::instante($escala['data_escala'].' '.$escala['hora_saida']);
        $duracao = (float)$escala['duracao'];
        if ($partida === null || $duracao <= 0 || $duracao > 999.99) {
            throw new InvalidArgumentException('A programação registrada precisa de partida e duração válidas.');
        }
        $fim = $partida->modify('+'.(int)round($duracao*3600).' seconds');
        $partidaEstimada = $partida->modify('+'.($minutos*60).' seconds');
        $fimEstimado = $fim->modify('+'.($minutos*60).' seconds');
        [$inicioEfetivo,$precisaoInicio] = self::informado($entrada['hora_saida_real'] ?? null,$partida);
        [$fimEfetivo,$precisaoFim] = self::informado($entrada['hora_fim_real'] ?? null,$fim,$inicioEfetivo ?? $partidaEstimada);
        if ($fimEfetivo !== null && $fimEfetivo <= ($inicioEfetivo ?? $partida)) {
            throw new InvalidArgumentException('O fim informado precisa ser posterior à saída da viagem.');
        }

        $pedidoOcorrido = $entrada['ocorrido_em'] ?? null;
        $agora = self::agora();
        $ocorrido = $pedidoOcorrido === null ? $agora : (is_string($pedidoOcorrido) ? self::instante($pedidoOcorrido) : null);
        if ($ocorrido === null || $ocorrido > $agora) {
            throw new InvalidArgumentException('O instante do registro precisa ser válido e não pode estar no futuro.');
        }
        if (($inicioEfetivo !== null && $inicioEfetivo > $ocorrido) || ($fimEfetivo !== null && $fimEfetivo > $ocorrido)) {
            throw new InvalidArgumentException('Um horário futuro deve ser registrado como estimativa.');
        }

        $referencia = null;
        if (isset($entrada['retifica_evento_id'])) {
            $referencia = filter_var($entrada['retifica_evento_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if ($referencia === false || mb_strlen(trim($motivo ?? '')) < 8 || ($inicioEfetivo === null && $fimEfetivo === null)) {
                throw new InvalidArgumentException('Informe a versão, os horários observados e o motivo da retificação.');
            }
        }
        $pedido = $entrada['id_requisicao'] ?? null;
        if ($pedido !== null && (!is_string($pedido) || !preg_match('/\A[A-Za-z0-9._:-]{8,128}\z/',$pedido))) {
            throw new InvalidArgumentException('O identificador de reenvio é inválido.');
        }
        $classificacao = $referencia !== null ? 'RETIFICADO'
            : (($inicioEfetivo === null && $fimEfetivo === null) ? 'ESTIMADO' : 'INFORMADO');
        $assinatura = self::digest([$id,$this->cd,$ator,$motivo,$minutos,self::utc($inicioEfetivo),self::utc($fimEfetivo),
            $precisaoInicio,$precisaoFim,$referencia,$pedidoOcorrido === null ? null : self::utc($ocorrido)]);
        $chave = $pedido === null ? $assinatura : self::digest(['requisicao',$id,$this->cd,$pedido]);

        $existente = $this->buscar('AND chave_requisicao=?',[$id,$chave])[0] ?? null;
        if ($existente !== null) {
            if (!hash_equals($existente['dados']['solicitacao_hash'],$assinatura)) {
                throw new DomainException('O mesmo identificador já foi utilizado em outro registro.',409);
            }
            return ['evento'=>self::resumir($existente),'reexecutada'=>true];
        }

        $vigente = $this->buscar("AND JSON_UNQUOTE(JSON_EXTRACT(dados,'$.aplicado')) = 'true' ORDER BY id DESC LIMIT 1",[$id])[0] ?? null;
        $causa = null;
        if ($referencia !== null && ($vigente === null || $referencia !== (int)$vigente['id'] ||
            self::utc($ocorrido) < $vigente['ocorrido_em'] || $vigente['classificacao'] === 'ESTIMADO')) {
            throw new DomainException('A retificação deve apontar para a última versão informada ou retificada.',409);
        }
        if ($referencia !== null && (($vigente['inicio_efetivo'] !== null && $inicioEfetivo === null)
            || ($vigente['fim_efetivo'] !== null && $fimEfetivo === null))) {
            throw new InvalidArgumentException('Inclua na retificação todos os instantes já informados.');
        }
        if ($vigente !== null && $referencia === null) {
            if (self::utc($ocorrido) < $vigente['ocorrido_em'] ||
                ($pedidoOcorrido !== null && self::utc($ocorrido) === $vigente['ocorrido_em'])) {
                $causa = 'FORA_DE_ORDEM';
            } elseif (($vigente['inicio_efetivo'] !== null && $vigente['inicio_efetivo'] !== self::utc($inicioEfetivo))
                || ($vigente['fim_efetivo'] !== null && $vigente['fim_efetivo'] !== self::utc($fimEfetivo))) {
                $causa = 'DIVERGENCIA_EXIGE_RETIFICACAO';
            }
        }
        $fimOperacional = $fimEfetivo ?? (($inicioEfetivo !== null)
            ? $inicioEfetivo->modify('+'.(int)round($duracao*3600).' seconds') : $fimEstimado);
        $atingeFim = max($fimOperacional,$fim);
        if ((int)$atingeFim->format('Y') > 9999 || (int)$partidaEstimada->format('Y') > 9999) {
            throw new InvalidArgumentException('A projeção excede o limite de datas suportadas.');
        }
        $dados = [
            'solicitacao_hash'=>$assinatura,'motivo'=>$motivo,'atraso_saida_minutos'=>$minutos,
            'atraso_termino_minutos'=>(int)ceil(($atingeFim->getTimestamp()-$fim->getTimestamp())/60),
            'aplicado'=>$causa===null,'causa_nao_aplicacao'=>$causa,
            'programacao'=>['rota'=>$escala['id_rota'],'data'=>$escala['data_escala'],
                'partida'=>self::local($partida),'fim'=>self::local($fim),'duracao_hs'=>$duracao,
                'hash_paradas'=>$escala['hash_paradas'] ?? null],
            'saida_estimada'=>self::local($inicioEfetivo === null ? $partidaEstimada : null),
            'fim_estimado'=>self::local($fimEfetivo === null ? $fimOperacional : null),
            'fim_operacional_local'=>self::local($atingeFim),
            'precisao_inicio'=>$precisaoInicio,'precisao_fim'=>$precisaoFim,
            'entrada_temporal'=>['inicio'=>$entrada['hora_saida_real'] ?? null,'fim'=>$entrada['hora_fim_real'] ?? null,
                'ocorrido_em'=>$pedidoOcorrido],
        ];
        if ($vigente === null) {
            $stmt = $this->db->prepare('SELECT * FROM atrasos_mbescala WHERE id_escala=?');
            $stmt->execute([$id]);
            $legado = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($legado) $dados['legado_sem_proveniencia'] = $legado;
        }

        $fonte = 'apontamento_operacional';
        $ocorridoUtc = self::utc($ocorrido);
        $inicioUtc = self::utc($inicioEfetivo);
        $fimUtc = self::utc($fimEfetivo);
        $hash = self::digest([$this->cd,$id,$chave,$fonte,$classificacao,self::FUSO,$inicioUtc,$fimUtc,$ocorridoUtc,$ator,$dados,$referencia]);
        $stmt = $this->db->prepare('INSERT INTO '.self::TABELA.' (sigla_cd,id_escala,chave_requisicao,fonte,classificacao,
            fuso_horario,inicio_efetivo,fim_efetivo,ocorrido_em,criado_em,id_usuario,dados,hash_evento,retifica_evento_id)
            VALUES (?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),?,?,?,?)');
        $stmt->execute([$this->cd,$id,$chave,$fonte,$classificacao,self::FUSO,$inicioUtc,$fimUtc,$ocorridoUtc,$ator,
            json_encode($dados,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$hash,$referencia]);
        $evento = self::resumir(['id'=>$this->db->lastInsertId(),'id_escala'=>$id,'fonte'=>$fonte,'classificacao'=>$classificacao,
            'fuso_horario'=>self::FUSO,'inicio_efetivo'=>$inicioUtc,'fim_efetivo'=>$fimUtc,'ocorrido_em'=>$ocorridoUtc,
            'id_usuario'=>$ator,'dados'=>$dados,'hash_evento'=>$hash,'retifica_evento_id'=>$referencia]);
        return ['evento'=>$evento,'reexecutada'=>false];
    }

    public function historico(int $id, int $antes=PHP_INT_MAX): array
    {
        return array_map(self::resumir(...),$this->buscar('AND id < ? ORDER BY id DESC LIMIT 101',[$id,$antes]));
    }

    public function vigentes(array $ids): array
    {
        if ($ids === [] || !self::disponivel($this->db)) return [];
        $in = implode(',',array_fill(0,count($ids),'?'));
        $stmt = $this->db->prepare('SELECT e.* FROM '.self::TABELA.' e JOIN (
            SELECT MAX(id) AS id FROM '.self::TABELA." WHERE sigla_cd=? AND id_escala IN ($in)
                AND JSON_UNQUOTE(JSON_EXTRACT(dados,'$.aplicado')) = 'true' GROUP BY id_escala) x ON x.id=e.id");
        $stmt->execute([$this->cd,...$ids]);
        $registros = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
            $linha['dados'] = json_decode($linha['dados'],true,flags:JSON_THROW_ON_ERROR);
            $registros[(int)$linha['id_escala']] = self::resumir($linha);
        }
        return $registros;
    }

    private function buscar(string $condicao, array $args): array
    {
        $stmt = $this->db->prepare('SELECT * FROM '.self::TABELA.' WHERE sigla_cd=? AND id_escala=? '.$condicao);
        $stmt->execute([$this->cd,...$args]);
        return array_map(static function(array $linha): array {
            $linha['dados'] = json_decode($linha['dados'],true,flags:JSON_THROW_ON_ERROR);
            return $linha;
        },$stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public static function semProva(bool $temAtraso): array
    {
        return ['classificacao'=>$temAtraso ? 'DESCONHECIDO' : 'PROGRAMADO',
            'inicio_efetivo'=>null,'fim_efetivo'=>null,'repouso_real_comprovado'=>false];
    }

    private static function resumir(array $linha): array
    {
        $dados = $linha['dados'];
        return ['id'=>(int)$linha['id'],'id_escala'=>(int)$linha['id_escala'],
            'fonte'=>$linha['fonte'],'classificacao'=>$linha['classificacao'],'fuso_horario'=>$linha['fuso_horario'],
            'ocorrido_em_utc'=>$linha['ocorrido_em'],'id_usuario'=>isset($linha['id_usuario']) ? (int)$linha['id_usuario'] : null,
            'hash_evento'=>$linha['hash_evento'],'retifica_evento_id'=>isset($linha['retifica_evento_id']) ? (int)$linha['retifica_evento_id'] : null,
            'inicio_efetivo'=>self::doUtc($linha['inicio_efetivo']),'fim_efetivo'=>self::doUtc($linha['fim_efetivo']),
            'repouso_real_comprovado'=>false] + array_diff_key($dados,['solicitacao_hash'=>true]);
    }

    private static function digest(array $campos): string
    {
        return hash('sha256',json_encode(self::ordenar($campos),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }

    private static function ordenar(array $valor): array
    {
        if (!array_is_list($valor)) ksort($valor,SORT_STRING);
        return array_map(static fn (mixed $item): mixed => is_array($item) ? self::ordenar($item) : $item,$valor);
    }
}
