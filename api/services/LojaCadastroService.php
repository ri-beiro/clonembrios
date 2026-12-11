<?php
/**
 * Fase 2 — Cadastro de lojas, reutilizando SOMENTE pegada_cache_mbescala.
 * Os valores pertencem ao CD+rota+loja no esquema atual; nada altera
 * automaticamente o dia da rota, as escalas ou os cálculos já publicados.
 */
class LojaCadastroService {
    private PDO $conn;
    private string $cd;

    public function __construct(PDO $conn, string $cd) {
        $this->conn = $conn;
        $this->cd = $cd;
    }

    private static function metricsOk(array $r): bool {
        return $r['distancia_km'] !== null && $r['tempo_minutos'] !== null
            && (float)$r['distancia_km'] >= 0 && (int)$r['tempo_minutos'] > 0;
    }

    private static function snapshot(array $r): string {
        return hash('sha256', json_encode([
            (string)$r['id'], (string)$r['id_rota'], (string)$r['sigla_loja'],
            (string)($r['endereco'] ?? ''), self::coord($r['lat']??null,90),self::coord($r['lng']??null,180),
            $r['distancia_km'] === null ? null : number_format((float)$r['distancia_km'], 2, '.', ''),
            $r['tempo_minutos'] === null ? null : (int)$r['tempo_minutos'],
            (string)($r['data_atualizacao'] ?? '')
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Todos os valores são isolados pelo CD da sessão. */
    public function listar(): array {
        $st = $this->conn->prepare(
            'SELECT c.id, c.id_rota, c.sigla_loja, c.endereco, c.distancia_km,
                    c.tempo_minutos, c.lat, c.lng, c.origem_lat, c.origem_lon, c.data_atualizacao, r.dia_semana, r.situacao
               FROM pegada_cache_mbescala c
               LEFT JOIN rotas_mbescala r ON r.id = c.id_rota AND r.sigla_cd = c.sigla_cd
              WHERE c.sigla_cd = ?
              ORDER BY c.sigla_loja, c.id_rota'
        );
        $st->execute([$this->cd]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $porLoja = []; $locais=[];
        foreach ($rows as $r) {
            $e=self::enderecoNormalizado($r['endereco']??'');if($e!=='')$locais[$r['sigla_loja']]['end'][$e]=true;
            if(isset($r['lat'],$r['lng']))$locais[$r['sigla_loja']]['pts'][number_format((float)$r['lat'],7,'.','').':'.number_format((float)$r['lng'],7,'.','')]=true;
            if (self::metricsOk($r)) {
                $porLoja[$r['sigla_loja']][number_format((float)$r['distancia_km'], 2, '.', '')
                    . ':' . (int)$r['tempo_minutos']] = true;
            }
        }
        $lojas = []; $divergentes=[];
        $completos = 0;
        $pendentes = 0;
        foreach ($rows as &$r) {
            $r['distancia_km'] = $r['distancia_km'] === null ? null : (float)$r['distancia_km'];
            $r['tempo_minutos'] = $r['tempo_minutos'] === null ? null : (int)$r['tempo_minutos'];
            $r['completo'] = self::metricsOk($r);
            $r['localizacao_divergente']=count($locais[$r['sigla_loja']]['end']??[])>1||count($locais[$r['sigla_loja']]['pts']??[])>1;
            $r['divergente'] = $r['localizacao_divergente']||count($porLoja[$r['sigla_loja']] ?? []) > 1;
            if($r['divergente'])$divergentes[$r['sigla_loja']]=true;
            $r['sem_rota'] = $r['dia_semana'] === null;
            $r['snapshot'] = self::snapshot($r);
            $lojas[$r['sigla_loja']] = true;
            if ($r['completo']) $completos++; else $pendentes++;
        }
        unset($r);
        return ['status' => 'sucesso', 'dados' => $rows, 'resumo' => [
            'registros' => count($rows), 'lojas' => count($lojas),
            'completos' => $completos, 'pendentes' => $pendentes,
            'divergentes' => count($divergentes)
        ]];
    }

    public static function km($value): ?float {
        if ($value === '' || $value === null) return null;
        if (is_int($value) || is_float($value)) $v = (float)$value;
        else {
            $raw = trim((string)$value);
            if (preg_match('/^\d{1,3}(\.\d{3})+,\d{1,2}$/', $raw)) $raw = str_replace(',', '.', str_replace('.', '', $raw));
            else $raw = str_replace(',', '.', $raw);
            if (!preg_match('/^\d+(\.\d{1,2})?$/', $raw)) throw new InvalidArgumentException('KM deve ser numérico (até duas casas decimais).');
            $v = (float)$raw;
        }
        if (!is_finite($v) || $v < 0 || $v > 999999.99) throw new InvalidArgumentException('KM fora do intervalo permitido.');
        return round($v, 2);
    }

    public static function minutos($value): ?int {
        if ($value === '' || $value === null) return null;
        $v = (string)$value;
        if (!preg_match('/^[1-9]\d*$/', $v) || (float)$v > 10080) {
            throw new InvalidArgumentException('Tempo deve ser inteiro positivo em minutos (máximo 10080).');
        }
        return (int)$v;
    }

    public static function coord(mixed $value,int $limite):?float {
        if($value===null||$value==='')return null;
        if(!is_int($value)&&!is_float($value)&&(!is_string($value)||!preg_match('/^-?\d+(?:[.,]\d{1,7})?$/D',trim($value))))throw new InvalidArgumentException('Coordenada inválida.');
        $v=(float)str_replace(',','.',(string)$value);if(!is_finite($v)||abs($v)>$limite)throw new InvalidArgumentException('Coordenada fora do intervalo.');return round($v,7);
    }
    public static function enderecoNormalizado(mixed $v):string {return strtoupper(preg_replace('/\s+/u',' ',trim((string)$v))??'');}
    /** Relocation invalidates old road measurements. No external geocoding. */
    public static function localizacaoAlterada(array $old,array $novo):bool {
        return self::enderecoNormalizado($old['endereco']??'')!==self::enderecoNormalizado($novo['endereco']??'')
            ||self::coord($old['lat']??null,90)!==self::coord($novo['lat']??null,90)||self::coord($old['lng']??null,180)!==self::coord($novo['lng']??null,180);
    }
    private static function normalizar(array $r): array {
        $rota = strtoupper(trim((string)($r['id_rota'] ?? '')));
        $loja = strtoupper(trim((string)($r['sigla_loja'] ?? '')));
        $endereco = trim((string)($r['endereco'] ?? ''));
        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{0,49}$/', $rota)
            || !preg_match('/^[A-Z0-9][A-Z0-9_-]{0,49}$/', $loja)) {
            throw new InvalidArgumentException('Rota e loja obrigatórias (até 50 caracteres alfanuméricos, hífen ou underscore).');
        }
        if (strlen($endereco) > 300) throw new InvalidArgumentException('Endereço acima de 300 caracteres.');
        $lat=self::coord($r['lat']??null,90);$lng=self::coord($r['lng']??null,180);
        if(($lat===null)!==($lng===null)||($lat===0.0&&$lng===0.0))throw new InvalidArgumentException('Informe um par de coordenadas válido ou deixe ambos vazios.');
        if($lat!==null&&$endereco==='')throw new InvalidArgumentException('Informe o endereço junto com as coordenadas.');
        return [
            'lat'=>$lat,'lng'=>$lng,'coord_enviada'=>array_key_exists('lat',$r)||array_key_exists('lng',$r),'confirmar_localizacao'=>($r['confirmar_localizacao']??false)===true,'confirmar_novas_metricas'=>($r['confirmar_novas_metricas']??false)===true,
            'id_rota' => $rota, 'sigla_loja' => $loja, 'endereco' => $endereco,
            'distancia_km' => self::km($r['distancia_km'] ?? null),
            'tempo_minutos' => self::minutos($r['tempo_minutos'] ?? null),
            'expected_snapshot' => isset($r['expected_snapshot']) ? (string)$r['expected_snapshot'] : null,
        ];
    }

    private function referencia(bool $forUpdate): array {
        $suffix = $forUpdate ? ' FOR UPDATE' : '';
        $r = $this->conn->prepare('SELECT id, sigla_cd FROM rotas_mbescala WHERE sigla_cd = ?' . $suffix);
        $r->execute([$this->cd]);
        $rotas = [];
        foreach ($r->fetchAll(PDO::FETCH_ASSOC) as $row) $rotas[strtoupper((string)$row['id'])] = true;
        $c = $this->conn->prepare('SELECT id, id_rota, sigla_loja, endereco, distancia_km, tempo_minutos, lat, lng, data_atualizacao
            FROM pegada_cache_mbescala WHERE sigla_cd = ?' . $suffix);
        $c->execute([$this->cd]);
        $cache = [];
        foreach ($c->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cache[strtoupper($row['id_rota']) . '|' . strtoupper($row['sigla_loja'])] = $row;
        }
        return [$rotas, $cache];
    }

    /** Reaproveita distância/tempo de outra rota SOMENTE se houver consenso e endereço compatível.
     * Nunca busca outros CDs: $cache veio filtrado por sigla_cd da sessão.
     */
    private static function metricasConsistentes(string $loja, string $endereco, array $cache): ?array {
        $assinaturas = [];
        $referencia = null; $pontos=[];
        $normalizar = [self::class,'enderecoNormalizado'];
        $enderecoNormalizado = $normalizar($endereco);
        foreach ($cache as $item) {
            if (strtoupper((string)$item['sigla_loja']) !== $loja) continue;
            $enderecoCache = $normalizar($item['endereco'] ?? '');
            if($enderecoCache!==''&&$enderecoNormalizado!==$enderecoCache)return null;
            if(isset($item['lat'],$item['lng']))$pontos[number_format((float)$item['lat'],7,'.','').':'.number_format((float)$item['lng'],7,'.','')]=true;
            if(count($pontos)>1)return null;
            if(!self::metricsOk($item))continue;
            if ($enderecoNormalizado === '' || $enderecoCache === '') return null;
            $assinatura = number_format((float)$item['distancia_km'], 2, '.', '') . ':' . (int)$item['tempo_minutos'];
            $assinaturas[$assinatura] = true;
            $referencia = ['distancia_km'=>(float)$item['distancia_km'], 'tempo_minutos'=>(int)$item['tempo_minutos']];
            if (count($assinaturas) > 1) return null;
        }
        return count($assinaturas) === 1 ? $referencia : null;
    }

    /** Validação sem escrita + plano determinístico, reavaliado após lock na aplicação. */
    private function planejar(array $rows, bool $overwrite, array $rotas, array $cache): array {
        if (!$rows || count($rows) > 2500) throw new InvalidArgumentException('Informe de 1 a 2500 linhas por operação.');
        $vistos = [];
        $itens = []; $erros = []; $quantidades = ['inserir'=>0,'preencher'=>0,'substituir'=>0,'inalterado'=>0,'pendente'=>0,'conflito'=>0];
        foreach ($rows as $idx => $row) {
            try {
                if (!is_array($row)) throw new InvalidArgumentException('Linha inválida.');
                $n = self::normalizar($row);
                $key = $n['id_rota'] . '|' . $n['sigla_loja'];
                if (isset($vistos[$key])) throw new InvalidArgumentException('Loja repetida para a mesma rota no arquivo.');
                $vistos[$key] = true;
                if (!isset($rotas[$n['id_rota']])) throw new InvalidArgumentException('Rota não cadastrada neste CD. Cadastre a rota primeiro.');
                $old = $cache[$key] ?? null;
                // Se a linha ainda não tem métricas, reaproveitar outra rota do mesmo CD
                // somente quando KM, minutos e endereço não apresentam divergências.
                if ((!$old || ($old['distancia_km'] === null && $old['tempo_minutos'] === null && self::enderecoNormalizado($old['endereco']??'')===self::enderecoNormalizado($n['endereco'])))
                    && !$n['coord_enviada']
                    && $n['distancia_km'] === null && $n['tempo_minutos'] === null) {
                    // A referência deve bater com o endereço HISTÓRICO da linha, caso exista.
                    $enderecoReferencia = ($old && trim((string)($old['endereco'] ?? '')) !== '')
                        ? (string)$old['endereco'] : $n['endereco'];
                    $padrao = self::metricasConsistentes($n['sigla_loja'], $enderecoReferencia, $cache);
                    if ($padrao !== null) {
                        if ($n['distancia_km'] === null) $n['distancia_km'] = $padrao['distancia_km'];
                        if ($n['tempo_minutos'] === null) $n['tempo_minutos'] = $padrao['tempo_minutos'];
                    }
                }
                if ($old && $n['expected_snapshot'] !== null && $n['expected_snapshot'] !== self::snapshot($old)) {
                    throw new InvalidArgumentException('Registro alterado por outra operação. Recarregue a lista.');
                }
                $acao = 'inalterado'; $novo = $n; $localizacaoAlterada=false;
                if($n['lat']!==null&&!$n['confirmar_localizacao']&&(!$old||self::coord($old['lat']??null,90)!==$n['lat']||self::coord($old['lng']??null,180)!==$n['lng']))throw new InvalidArgumentException('Confirme manualmente as coordenadas informadas.');
                if (!$old) {
                    $acao = ($n['distancia_km'] !== null && $n['tempo_minutos'] !== null) ? 'inserir' : 'pendente';
                } else {
                    // Valores em branco preservam métricas apenas enquanto a localização não muda.
                    $novo['endereco'] = ($n['endereco'] !== '')
                        ? $n['endereco'] : (string)($old['endereco'] ?? '');
                    $novo['lat']=($n['coord_enviada'])?$n['lat']:self::coord($old['lat']??null,90);
                    $novo['lng']=($n['coord_enviada'])?$n['lng']:self::coord($old['lng']??null,180);
                    if(self::enderecoNormalizado($old['endereco']??'')!==self::enderecoNormalizado($novo['endereco'])&&(!$n['confirmar_localizacao']||!$n['coord_enviada']))$novo['lat']=$novo['lng']=null;
                    $novo['distancia_km'] = $n['distancia_km'] ?? ($old['distancia_km'] === null ? null : (float)$old['distancia_km']);
                    $novo['tempo_minutos'] = $n['tempo_minutos'] ?? ($old['tempo_minutos'] === null ? null : (int)$old['tempo_minutos']);
                    $localizacaoAlterada=self::localizacaoAlterada($old,$novo);
                    if($localizacaoAlterada){
                        if($n['confirmar_novas_metricas']&&(!$n['confirmar_localizacao']||$novo['lat']===null||$novo['lng']===null))throw new InvalidArgumentException('Confirme o novo ponto antes de informar métricas do novo endereço.');
                        $novo['distancia_km']=$n['confirmar_novas_metricas']?$n['distancia_km']:null;
                        $novo['tempo_minutos']=$n['confirmar_novas_metricas']?$n['tempo_minutos']:null;
                    }
                    $alterou = $localizacaoAlterada || $novo['endereco'] !== (string)($old['endereco'] ?? '')
                        || ($novo['distancia_km'] === null ? null : number_format($novo['distancia_km'], 2, '.', '')) !== ($old['distancia_km'] === null ? null : number_format((float)$old['distancia_km'], 2, '.', ''))
                        || $novo['tempo_minutos'] !== ($old['tempo_minutos'] === null ? null : (int)$old['tempo_minutos']);
                    if ($alterou) {
                        $conflita = $localizacaoAlterada || ($n['endereco'] !== '' && trim((string)($old['endereco'] ?? '')) !== '' && $novo['endereco'] !== $old['endereco'])
                            || ($n['distancia_km'] !== null && $old['distancia_km'] !== null && number_format($n['distancia_km'], 2, '.', '') !== number_format((float)$old['distancia_km'], 2, '.', ''))
                            || ($n['tempo_minutos'] !== null && $old['tempo_minutos'] !== null && $n['tempo_minutos'] !== (int)$old['tempo_minutos']);
                        $acao = $conflita ? ($overwrite ? 'substituir' : 'conflito') : 'preencher';
                    }
                }
                $quantidades[$acao]++;
                $itens[] = ['linha'=>$idx + 2, 'rota'=>$n['id_rota'], 'loja'=>$n['sigla_loja'],
                    'acao'=>$acao,'localizacao_alterada'=>$localizacaoAlterada, 'novo'=>$novo, 'antigo'=>$old, 'snapshot'=>$old ? self::snapshot($old) : null];
            } catch (InvalidArgumentException $e) {
                $erros[] = ['linha'=>$idx + 2, 'motivo'=>$e->getMessage()];
            }
        }
        $fingerprint = array_map(fn($i) => [$i['rota'],$i['loja'],$i['novo']['endereco'],
            $i['novo']['distancia_km'],$i['novo']['tempo_minutos'],$i['novo']['lat'],$i['novo']['lng'],$i['snapshot']], $itens);
        return ['itens'=>$itens, 'erros'=>$erros, 'contagem'=>$quantidades,
            'token'=>hash('sha256', json_encode($fingerprint,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))];
    }

    public function previa(array $rows, bool $overwrite): array {
        [$rotas,$cache] = $this->referencia(false);
        $p = $this->planejar($rows, $overwrite, $rotas, $cache);
        // Não expor registros internos completos no retorno (somente ação por linha).
        return ['status'=>'sucesso','token'=>$p['token'], 'contagem'=>$p['contagem'],
            'erros'=>$p['erros'], 'linhas'=>array_map(fn($i)=>[
                'linha'=>$i['linha'],'rota'=>$i['rota'],'loja'=>$i['loja'],'acao'=>$i['acao'],'localizacao_alterada'=>$i['localizacao_alterada']
            ], $p['itens'])];
    }

    public function aplicar(array $rows, bool $overwrite, string $token, string $usuario): array {
        if ($token === '') throw new InvalidArgumentException('Faça a prévia antes de gravar.');
        $this->conn->beginTransaction();
        try {
            [$rotas,$cache] = $this->referencia(true);
            $p = $this->planejar($rows, $overwrite, $rotas, $cache);
            if (!hash_equals($p['token'], $token)) throw new RuntimeException('Dados mudaram após a prévia. Refaça a conferência.');
            if ($p['erros'] || $p['contagem']['conflito']) throw new InvalidArgumentException('Existem erros ou conflitos. Nenhum registro foi alterado.');
            $insert = $this->conn->prepare('INSERT INTO pegada_cache_mbescala
                (sigla_cd,id_rota,sigla_loja,endereco,distancia_km,tempo_minutos,lat,lng)
                VALUES (?,?,?,?,?,?,?,?)');
            $update = $this->conn->prepare('UPDATE pegada_cache_mbescala
                SET endereco = ?, distancia_km = ?, tempo_minutos = ?, lat=?, lng=?, data_atualizacao = CURRENT_TIMESTAMP
                WHERE id = ? AND sigla_cd = ?');
            foreach ($p['itens'] as $i) {
                $acao = $i['acao'];
                if ($acao === 'inalterado') continue;
                $n = $i['novo'];
                if ($acao === 'inserir' || $acao === 'pendente') {
                    $insert->execute([$this->cd,$i['rota'],$i['loja'],
                        $n['endereco'] !== '' ? $n['endereco'] : null,$n['distancia_km'],$n['tempo_minutos'],$n['lat'],$n['lng']]);
                } else {
                    $update->execute([$n['endereco'] !== '' ? $n['endereco'] : null,
                        $n['distancia_km'],$n['tempo_minutos'],$n['lat'],$n['lng'],$i['antigo']['id'],$this->cd]);
                }
            }
            $this->conn->commit();
            error_log(sprintf('[MBEscala/Loja] cd=%s usuario=%s inseridos=%d pendentes=%d preenchidos=%d substituidos=%d',
                $this->cd, preg_replace('/[^a-zA-Z0-9._@-]/','', $usuario),
                $p['contagem']['inserir'], $p['contagem']['pendente'],
                $p['contagem']['preencher'], $p['contagem']['substituir']));
            return ['status'=>'sucesso','msg'=>'Cadastro atualizado. Rotas existentes não foram recalculadas automaticamente.',
                'contagem'=>$p['contagem']];
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) $this->conn->rollBack();
            throw $e;
        }
    }
}
