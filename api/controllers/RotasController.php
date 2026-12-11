<?php
require_once __DIR__ . '/../services/ClassificacaoRota.php';
require_once __DIR__ . '/../services/RegularizacaoMalhaV9820.php';
/**
 * RotasController.php — MBEscala V2.6 (Multi-CD)
 * Todas as queries filtradas por sigla_cd.
 */
class RotasController {
    private $conn;
    private $sigla_cd;
    private $perfil;

    public function __construct($sigla_cd = 'CDFT', $perfil = 'admin') {
        $database = new Database();
        $this->conn     = $database->getConnection();
        $this->sigla_cd = $sigla_cd;
        $this->perfil   = $perfil;
    }

    /** Mantem a formula existente: ida +10min, operacao lojas, retorno +10min. */
    private static function calcularPlanosImportacao(array $rotas, array $cache): array {
        $planos = [];
        foreach ($rotas as $r) {
            $paradas = $r['paradas'] ?? [];
            if (!$paradas) continue;
            usort($paradas, static fn($a, $b) => strtotime($a['data'].' '.$a['hora']) <=> strtotime($b['data'].' '.$b['hora']));
            $pL = $paradas[0];
            $uL = $paradas[count($paradas) - 1];
            $idaCache = $cache[$r['id']][$pL['sigla']] ?? null;
            $voltaCache = $cache[$r['id']][$uL['sigla']] ?? null;
            if (!$idaCache || !$voltaCache) throw new RuntimeException('Dados de KM/minutos ausentes na rota ' . $r['id']);
            $ida = (int)$idaCache['tempo_minutos'] + 10;
            $volta = (int)$voltaCache['tempo_minutos'] + 10;
            // Preservar offsets reais, inclusive quando nao ha parada no dia intermediario.
            $jornada = DeslocamentoLocalService::calcularJornada($pL['data'], $pL['hora'], $uL['data'], $uL['hora']);
            $total = $ida + (int)$jornada['minutos'] + $volta;
            $decimal = round($total / 60, 2);
            $pernoite = DeslocamentoLocalService::detectarPernoite($pL['data'], $uL['data'], $decimal);
            $ehPernoite = $pernoite['eh_pernoite'] ? 1 : 0;
            $saida = '00:00:00';
            if (!$ehPernoite) $saida = date('H:i:s', strtotime($pL['data'].' '.$pL['hora']) - $ida * 60);
            $planos[(string)$r['id']] = [
                'primeira_loja_data' => $pL['data'], 'primeira_loja_hora' => $pL['hora'],
                'ultima_loja_data' => $uL['data'], 'ultima_loja_hora' => $uL['hora'],
                'tempo_pegada_minutos' => $ida, 'tempo_pegada_decimal' => round($ida / 60, 2),
                'distancia_cd_loja1_km' => round((float)$idaCache['distancia_km'], 2),
                'horario_saida' => $saida, 'duracao_estimada_hs' => $decimal,
                'tempo_jornada_total_minutos' => $total,
                'tempo_jornada_total_hm' => intdiv($total, 60) . 'h ' . ($total % 60) . 'm',
                'eh_pernoite_calculado' => $ehPernoite, 'is_pernoite' => $ehPernoite,
                'motivo_pernoite' => $pernoite['motivo'], 'qtd_dias_rota' => $pernoite['qtd_dias'],
                'paradas_json' => json_encode($paradas, JSON_UNESCAPED_UNICODE),
            ];
        }
        return $planos;
    }

    /** TASK 011: agrega offload sem dupla contagem de descargas intermediarias. */
    private static function integrarOffloadNosPlanos(array &$planos, array $rotas,
        array $previsoes, array $atuais, array $analise): void
    {
        foreach ($rotas as $rota) {
            $id = (string)$rota['id'];
            if (!isset($planos[$id], $previsoes[$id])) continue;
            $base = $planos[$id];
            $extra = $previsoes[$id];
            $total = (int)$base['tempo_jornada_total_minutos'] + $extra['offload_ultima'];
            if ($total > 59939) throw new RuntimeException('Rota ' . $id . ': duracao acima do limite tecnico.');
            if (isset($atuais[$id])) {
                $item = $analise['itens'][$id];
                if (!in_array('paradas', $item['mudancas'], true)) {
                    OffloadImportacaoService::validarSemAjusteManual($atuais[$id], $base, $extra);
                }
            }
            $plano = &$planos[$id];
            $duracao = round($total / 60, 2);
            $pernoite = DeslocamentoLocalService::detectarPernoite(
                (string)$plano['primeira_loja_data'], (string)$plano['ultima_loja_data'], $duracao
            );
            if (!$pernoite['eh_pernoite'] && $total > 680) {
                throw new RuntimeException('Rota ' . $id . ': previsao ultrapassa 11h20 sem revisao de pernoite.');
            }
            $plano['duracao_estimada_hs'] = $duracao;
            $plano['tempo_jornada_total_minutos'] = $total;
            $plano['tempo_jornada_total_hm'] = intdiv($total,60) . 'h ' . ($total % 60) . 'm';
            if (isset($atuais[$id]) && !in_array('paradas', $analise['itens'][$id]['mudancas'], true)) {
                // Só offload: não reclassificar pernoite por alteração de CXS.
                foreach (['is_pernoite','eh_pernoite_calculado','motivo_pernoite','qtd_dias_rota'] as $campo) {
                    $plano[$campo] = $atuais[$id][$campo] ?? $plano[$campo];
                }
                $plano['horario_saida'] = $atuais[$id]['horario_saida'];
            } else {
                // Importação de nova programação mantém o contrato legado.
                $plano['is_pernoite'] = $plano['eh_pernoite_calculado'] = $pernoite['eh_pernoite'] ? 1 : 0;
                $plano['motivo_pernoite'] = $pernoite['motivo'];
                $plano['qtd_dias_rota'] = $pernoite['qtd_dias'];
            }
            $plano['paradas_json'] = json_encode($extra['paradas'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (strlen($plano['paradas_json']) > 60000) {
                throw new RuntimeException('Rota ' . $id . ': detalhes de offload excedem o espaco disponivel no cadastro.');
            }
            unset($plano);
        }
    }

    /** Amostra enxuta, sem enviar para a tela todos os milhares de detalhes. */
    private static function resumoPrevisoes(array $rotas, array $previsoes): array
    {
        $saida = [];
        foreach ($rotas as $rota) {
            $id = (string)$rota['id'];
            if (!isset($previsoes[$id])) continue;
            $p = $previsoes[$id];
            $saida[] = ['rota'=>$id, 'lojas'=>count($p['previsao']),
                'offload_total_minutos'=>$p['offload_total'],
                'offload_ultima_minutos'=>$p['offload_ultima'],
                'paradas'=>array_slice($p['previsao'], 0, 5)];
            if (count($saida) >= 12) break;
        }
        return $saida;
    }

    /** Recusa impactos sobre escalas futuras; bloquear durante o COMMIT. */
    private function validarMudancasImportacao(array $rotas, array $planos, bool $lock): void {
        $stmtRota = $this->conn->prepare('SELECT * FROM rotas_mbescala WHERE id = ? AND sigla_cd = ?' . ($lock ? ' FOR UPDATE' : ''));
        $stmtEscalas = $this->conn->prepare(
            "SELECT id FROM escalas_mbescala WHERE id_rota = ? AND data_escala >= CURDATE() "
            . "AND status_escala <> 'Cancelada' LIMIT 1" . ($lock ? ' FOR UPDATE' : '')
        );
        $stmtHistorico = $this->conn->prepare(
            "SELECT id FROM escalas_mbescala WHERE id_rota = ? LIMIT 1" . ($lock ? ' FOR UPDATE' : '')
        );
        foreach ($rotas as $rota) {
            $id = (string)$rota['id'];
            $stmtRota->execute([$id, $this->sigla_cd]);
            $atual = $stmtRota->fetch(PDO::FETCH_ASSOC);
            if (!$atual) continue;
            $proposta = $planos[$id] ?? null;
            $diferencas = ImportacaoRotasGuard::diferencas($atual, $rota, $proposta);
            // Mesmo com duracao total igual, uma descarga intermediaria alterada
            // afeta o planejamento e nao deve contornar a trava de escalas.
            if ($proposta !== null && OffloadImportacaoService::offloadDiferente(
                $atual, ['paradas'=>json_decode((string)$proposta['paradas_json'], true) ?: []]
            )) {
                $diferencas[] = 'offload';
            }
            if (!$diferencas) continue;
            // Pernoite exige a conciliacao especifica da proxima fase.
            if ($proposta !== null && (int)$atual['is_pernoite'] !== (int)$proposta['is_pernoite']) {
                throw new RuntimeException('Rota ' . $id . ': a importacao mudaria a classificacao de pernoite. Revise antes de atualizar.');
            }
            $stmtEscalas->execute([$id]);
            $futura = $stmtEscalas->fetch(PDO::FETCH_ASSOC);
            if ($futura) {
                throw new RuntimeException('Importacao bloqueada: rota ' . $id
                    . ' possui escala futura ' . $futura['id']
                    . '. Regularize/replaneje a escala antes de alterar ' . implode(', ', array_slice($diferencas,0,5)) . '.');
            }
            $stmtHistorico->execute([$id]);
            if ($stmtHistorico->fetch(PDO::FETCH_ASSOC)) {
                throw new RuntimeException('Importação bloqueada: rota ' . $id
                    . ' possui histórico de viagens. Revise a programação em um fluxo versionado antes de alterar '
                    . implode(', ', array_slice($diferencas, 0, 5)) . '.');
            }
        }
    }

    /** Valida tambem chamadas diretas: atributos HTML nao protegem o backend. */
    private static function normalizarCadastro(array $data): array {
        foreach (['id','grupo_exigido','dia_semana','situacao','horario_saida','duracao_estimada_hs'] as $campo) {
            if (!array_key_exists($campo, $data) || !is_scalar($data[$campo]) || is_bool($data[$campo])) {
                throw new InvalidArgumentException('Dados obrigatorios da rota ausentes ou invalidos: ' . $campo . '.');
            }
        }
        $data['id'] = trim((string)$data['id']);
        $data['grupo_exigido'] = trim((string)$data['grupo_exigido']);
        if (!preg_match('/^[A-Za-z0-9_-]{1,50}$/D', $data['id'])) {
            throw new InvalidArgumentException('Codigo de rota invalido. Use letras, numeros, hifen ou underscore.');
        }
        if ($data['grupo_exigido'] === '' || strlen($data['grupo_exigido']) > 50
            || preg_match('/[\x00-\x1f\x7f]/', $data['grupo_exigido'])) {
            throw new InvalidArgumentException('Grupo de rota invalido.');
        }
        if (!in_array($data['dia_semana'], ['Domingo','Segunda-feira','Terca-feira','Quarta-feira','Quinta-feira','Sexta-feira','Sabado'], true)
            || !in_array($data['situacao'], ['Ativa','Inativa'], true)) {
            throw new InvalidArgumentException('Dia da semana ou situacao da rota invalido.');
        }
        $hora = (string)$data['horario_saida'];
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $hora)) {
            throw new InvalidArgumentException('Horario de saida invalido.');
        }
        $data['horario_saida'] = strlen($hora) === 5 ? $hora . ':00' : $hora;
        foreach (['is_pernoite','is_restrito'] as $flag) {
            $valor = $data[$flag] ?? 0;
            if (!in_array($valor, [0,1,'0','1',false,true], true)) throw new InvalidArgumentException('Indicador de rota invalido.');
            $data[$flag] = (int)$valor;
        }
        $duracao = $data['duracao_estimada_hs'];
        if (!is_numeric($duracao) || !is_finite((float)$duracao) || (float)$duracao <= 0
            || (float)$duracao > 999.99 || (float)$duracao !== round((float)$duracao,2)) {
            throw new InvalidArgumentException('Duracao deve ser positiva, com ate duas casas decimais (maximo 999.99h).');
        }
        $data['duracao_estimada_hs'] = (float)$duracao;
        // Duração de cadastro não autoriza alocação; jornada longa será sinalizada.
        $cor = $data['cor'] ?? '#3b82f6';
        if (!is_string($cor) || !preg_match('/^#[a-fA-F0-9]{6}$/D', $cor)) throw new InvalidArgumentException('Cor da rota invalida.');
        $data['cor'] = $cor;
        $data['tempo_jornada_total_minutos'] = (int)round($data['duracao_estimada_hs'] * 60);
        $data['tempo_jornada_total_hm'] = intdiv($data['tempo_jornada_total_minutos'],60) . 'h ' . ($data['tempo_jornada_total_minutos'] % 60) . 'm';
        return $data;
    }

    /** Mesmo cálculo para diagnóstico, revisão e ativação. Sem chamadas externas. */
    private function carregarFontesMalha(array $entrada, bool $travar): array {
            $stmt = $this->conn->prepare('SELECT * FROM rotas_mbescala WHERE sigla_cd=? ORDER BY id' . ($travar ? ' FOR UPDATE' : ''));
            $stmt->execute([$this->sigla_cd]);
            $atuais = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
            $entrada=RegularizacaoMalhaV9820::aplicarEntrada($entrada,$atuais);
            $rotas=array_values(array_map(static fn($item)=>$item['rota'],$entrada));
            if ($travar) {
                $lock = $this->conn->prepare("SELECT e.id FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id=e.id_rota WHERE r.sigla_cd=? FOR UPDATE");
                $lock->execute([$this->sigla_cd]); $lock->fetchAll(PDO::FETCH_COLUMN);
            }
            $stmt = $this->conn->prepare("SELECT e.id_rota,
                SUM(CASE WHEN e.data_escala >= CURDATE() AND e.status_escala <> 'Cancelada' THEN 1 ELSE 0 END) AS futuras,
                SUM(CASE WHEN e.data_escala >= CURDATE() AND e.status_escala <> 'Cancelada' THEN 0 ELSE 1 END) AS historico,
                SUM(CASE WHEN e.data_escala >= CURDATE() AND e.status_escala <> 'Cancelada' AND e.id_motorista IS NOT NULL THEN 1 ELSE 0 END) AS motoristas_futuros,
                SUM(CASE WHEN e.data_escala >= CURDATE() AND e.status_escala <> 'Cancelada' AND e.id_veiculo IS NOT NULL THEN 1 ELSE 0 END) AS veiculos_futuros
                FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id=e.id_rota
                WHERE r.sigla_cd=? GROUP BY e.id_rota");
            $stmt->execute([$this->sigla_cd]);
            $vinculos = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id_rota');
            $stmt = $this->conn->prepare("SELECT vr.id_rota, COUNT(DISTINCT v.id) AS total,
                COUNT(DISTINCT CASE WHEN v.status='Disponivel' THEN v.id END) AS disponiveis
                FROM veiculo_rotas_mbescala vr
                JOIN rotas_mbescala r ON r.id=vr.id_rota AND r.sigla_cd=?
                JOIN veiculos_mbescala v ON v.id=vr.id_veiculo AND v.sigla_cd=r.sigla_cd
                JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
                GROUP BY vr.id_rota");
            $stmt->execute([$this->sigla_cd]);
            $frota = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id_rota');
            // A origem permanece AG. Nenhum UPDATE, INSERT, DELETE, API externa ou alteracao de escala.
            $cache = (new DeslocamentoLocalService($this->conn))->consultarRotas($this->sigla_cd, $rotas, $travar);
            $cadastros = OffloadImportacaoService::carregarCadastro($this->conn, $this->sigla_cd, $rotas, $travar);
            // Colisões globais são verificadas novamente antes da publicação.
            $ids = array_keys($entrada);
            $stmt = $this->conn->prepare('SELECT id FROM rotas_mbescala WHERE sigla_cd<>? AND id IN ('
                . implode(',',array_fill(0,count($ids),'?')) . ')' . ($travar ? ' FOR UPDATE' : ''));
            $stmt->execute(array_merge([$this->sigla_cd],$ids));
            $outros = array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN),true);
            return [$atuais,$vinculos,$frota,$cache,$cadastros,$outros,$entrada];
    }

    private function montarDiagnosticoMalha(array $entrada, bool $travar): array {
            $fontes=$this->carregarFontesMalha($entrada,$travar);
            [$atuais,$vinculos,$frota,$cache,$cadastros,$outros,$entrada]=$fontes;
            $resultado = MalhaV985Service::analisar($entrada, $atuais, $vinculos, $frota, $cache, $cadastros,
                static fn($rota,$dados) => self::calcularPlanosImportacao([$rota],$dados)[$rota['id']]);
            foreach ($resultado['itens'] as &$item) {
                if (isset($outros[$item['id']])) {
                    if (!$item['pendencias']) $resultado['resumo']['com_impedimentos']++;
                    $item['pendencias'][] = 'Código já cadastrado em outro CD; não transferir nem sobrescrever.';
                }
            }
            unset($item);
        $resultado['hash_fontes_calculo'] = MalhaV987Service::hash([$cache,$cadastros]);
        return [$resultado,$atuais,$cache,MalhaV987Service::hash($fontes)];
    }

    private function malhaV987(string $acao): void {
        if ($this->sigla_cd !== 'CDFT' || $this->perfil !== 'admin') {
            http_response_code(403); echo json_encode(['status'=>'erro','msg'=>'Operação exclusiva da administração CDFT.']); return;
        }
        require_once __DIR__ . '/../services/MalhaV987Service.php';
        require_once __DIR__ . '/../services/MalhaV9811Service.php';
        try {
            $svc = new MalhaV987Service($this->conn,$this->sigla_cd);
            $operacional=new MalhaV9811Service($this->conn,$this->sigla_cd);
            if ($acao === 'malha_v9820_fonte') { $q=$this->conn->prepare('SELECT id,fonte,hash_fonte FROM malha_revisoes_mbescala WHERE sigla_cd=? AND ativado_em IS NOT NULL ORDER BY id DESC LIMIT 1');$q->execute([$this->sigla_cd]);$r=$q->fetch(PDO::FETCH_ASSOC);if(!$r)throw new InvalidArgumentException('Nenhuma fonte publicada neste CD.');$f=json_decode($r['fonte'],true,512,JSON_THROW_ON_ERROR);if(!hash_equals($r['hash_fonte'],MalhaV987Service::hash($f)))throw new RuntimeException('Fonte inconsistente.');echo MalhaV987Service::json(['status'=>'sucesso','revisao'=>(int)$r['id'],'rotas'=>$f['rotas']]);return; }
            if ($acao === 'malha_v987_listar') { echo MalhaV987Service::json(['status'=>'sucesso','revisoes'=>$svc->listar()]); return; }
            if ($acao === 'malha_v987_backup') { $id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT); if(!$id)throw new InvalidArgumentException('Revisão inválida.'); echo MalhaV987Service::json(['status'=>'sucesso','backup'=>$svc->obter($id)]);return; }
            $raw=file_get_contents('php://input',false,null,0,5*1024*1024+1);
            if($raw===false||strlen($raw)>5*1024*1024)throw new InvalidArgumentException('Limite de 5 MB excedido.');
            $dados=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
            $ator = (int)($_SESSION['user_id'] ?? 0);
            if (!is_array($dados) || ($dados['confirmar']??null)!==true || $ator<1) throw new InvalidArgumentException('Confirmação explícita e usuário válido são obrigatórios.');
            // A consulta de estado não espera a sessão PHP nem a trava de planejamento.
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            if($acao==='malha_v987_ativar'&&($dados['etapa']??null)==='estado'){
                if(!is_int($dados['id']??null)||$dados['id']<1)throw new InvalidArgumentException('ID de revisão inválido.');
                $this->conn->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                $this->conn->beginTransaction();
                try{$estado=$operacional->estadoIndependente($dados['id']);$this->conn->commit();}
                catch(Throwable $e){if($this->conn->inTransaction())$this->conn->rollBack();throw $e;}
                echo MalhaV987Service::json($estado);return;
            }
            $resultado = $svc->serializar(function() use($svc,$operacional,$dados,$acao,$ator) {
                $rev = null;
                if ($acao==='malha_v987_ativar') {
                    if(!is_int($dados['id']??null))throw new InvalidArgumentException('ID de revisão inválido.');
                    $etapa=$dados['etapa']??'impacto';
                    $rev=$svc->obter($dados['id'],true,$etapa==='lote');
                    if(!in_array($etapa,['impacto','publicar','estado','lote','preparar_lote'],true))throw new InvalidArgumentException('Etapa inválida.');
                    if($etapa==='estado'||$rev['ativado_em']!==null){
                        if($etapa==='lote'&&$rev['ativado_em']!==null)return $operacional->lote((int)$rev['id'],$dados['limite']??3);
                        $estado=$operacional->estado((int)$rev['id']);
                        if($rev['ativado_em']!==null&&!$estado['ativada'])return ['status'=>'sucesso','ativada'=>true,'concluido'=>true,'legado'=>true,'revisao'=>(int)$rev['id']];
                        return $estado;
                    }
                    if($etapa==='lote')throw new InvalidArgumentException('Publique a malha antes de replanejar.');
                    $fonte=json_decode($rev['fonte'],true,512,JSON_THROW_ON_ERROR);
                    if(!hash_equals($rev['hash_fonte'],MalhaV987Service::hash($fonte)))throw new RuntimeException('Fonte da revisão inconsistente.');
                    if($etapa==='preparar_lote')return $operacional->prepararLote($rev,(string)($dados['hash']??''));
                    if($etapa==='publicar'){
                        $entrada=MalhaV985Service::preparar($fonte);
                        $fontes=$this->carregarFontesMalha($entrada,true);
                        return $operacional->publicarPreparada($rev,$fontes[0],MalhaV987Service::hash($fontes),$ator,(string)($dados['hash']??''));
                    }

                } else {
                    if(($dados['malha_completa']??null)!==true||($dados['aceitar_arredondamento']??null)!==true)throw new InvalidArgumentException('Confirme a abrangência da malha e o critério de CXS.');
                    $fonte=$dados['fonte']??null;
                    if(!is_array($fonte))throw new InvalidArgumentException('Fonte da planilha obrigatória.');
                }
                $entrada=MalhaV985Service::preparar($fonte);
                [$d,$atuais,$cache,$hashFontes]=$this->montarDiagnosticoMalha($entrada,true);
                if(!$rev)$fonte=MalhaV987Service::normalizarFonteNova($fonte,$d);
                if($rev){
                    $impacto=$operacional->impacto($rev,$d,$atuais,$cache['dados'],static fn($r,$c)=>self::calcularPlanosImportacao([$r],$c)[$r['id']],$fonte);
                    return $operacional->registrarPreparacao($rev,$impacto,$hashFontes);
                }
                $p=MalhaV987Service::prepararAtivacao($d,$atuais,$cache['dados'],static fn($r,$c)=>self::calcularPlanosImportacao([$r],$c)[$r['id']],$fonte['revisoes_rotas']??[]);
                return $svc->registrar($fonte,$d,$atuais,$p,(string)($dados['vigencia']??''),(string)($dados['motivo']??''),$ator,(string)($dados['token']??''));
            });
            if(($resultado['status']??null)==='bloqueado')http_response_code(409);
            echo MalhaV987Service::json($resultado);
        } catch (InvalidArgumentException|JsonException $e) {
            http_response_code(422);echo json_encode(['status'=>'erro','msg'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);
        } catch (PDOException $e) {
            error_log('[MBEscala/V989] banco: '.$e->getCode().' / '.(int)($e->errorInfo[1]??0));http_response_code(503);echo json_encode(MalhaV987Service::diagnosticarPDO($e),JSON_UNESCAPED_UNICODE);
        } catch (RuntimeException $e) {
            http_response_code(409);echo json_encode(['status'=>'erro','msg'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            error_log('[MBEscala/V987] '.get_class($e));http_response_code(500);echo json_encode(['status'=>'erro','msg'=>'Operação interrompida. Consulte as revisões antes de repetir.']);
        }
    }

    /** V98.5: diagnostico da nova estrutura, isolado da rotina de publicacao. */
    private function diagnosticoMalhaV985(array $data): void {
        if ($this->sigla_cd !== 'CDFT' || $this->perfil !== 'admin') {
            http_response_code(403);
            echo json_encode(['status'=>'erro','msg'=>'Diagnóstico V98.5 disponível apenas para administração do CDFT.']);
            return;
        }
        require_once __DIR__ . '/../services/MalhaV987Service.php';
        try {
            $entrada = MalhaV985Service::preparar($data);
            // Mesma estratégia de snapshot de leitura utilizada em PlanoVersoesRepositorio.
            $this->conn->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $this->conn->beginTransaction();
            [$resultado,$atuais,$cache] = $this->montarDiagnosticoMalha($entrada, false);
            require_once __DIR__ . '/../services/MalhaV987Service.php';
            $resultado['token_revisao'] = MalhaV987Service::hash([$resultado,$atuais]);
            // Metadados de apresentacao fora do token legado: nao invalidam revisoes anteriores.
            $resultado['propostas_cadastro'] = MalhaV987Service::propostasCadastro($resultado);
            $resultado['data_banco'] = (string)$this->conn->query('SELECT CURDATE()')->fetchColumn();
            echo json_encode($resultado, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (InvalidArgumentException $e) {
            http_response_code(422);
            echo json_encode(['status'=>'erro','msg'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            error_log('[MBEscala/V985] diagnostico: '.get_class($e));
            http_response_code(503);
            echo json_encode(['status'=>'erro','msg'=>'Diagnóstico indisponível. Nenhuma alteração aplicada.']);
        } finally {
            if ($this->conn->inTransaction()) $this->conn->rollBack();
        }
    }

    private function regularizarV9820(string $acao):void {
        if($this->sigla_cd!=='CDFT'||$this->perfil!=='admin'){http_response_code(403);echo json_encode(['status'=>'erro','msg'=>'Acesso restrito.']);return;}
        require_once __DIR__.'/../services/MalhaV987Service.php';
        try{
            $post=$acao==='regularizar_v9820';$dados=$post?json_decode(file_get_contents('php://input'),true,512,JSON_THROW_ON_ERROR):[];
            $id=$post?($dados['id']??''):($_GET['id']??'');
            if(!is_string($id)||!preg_match('/^[A-Z0-9_-]{1,50}$/D',$id))throw new InvalidArgumentException('Rota inválida.');
            $fn=function()use($id,$post,$dados){
                if($post){$q=$this->conn->prepare('SELECT id_revisao FROM malha_publicacao_operacional_mbescala WHERE sigla_cd=? AND concluido_em IS NULL LIMIT 1 FOR UPDATE');$q->execute([$this->sigla_cd]);if($q->fetchColumn())throw new DomainException('Conclua o replanejamento anterior.');}
                $q=$this->conn->prepare('SELECT * FROM rotas_mbescala WHERE id=? AND sigla_cd=?'.($post?' FOR UPDATE':''));$q->execute([$id,$this->sigla_cd]);$r=$q->fetch(PDO::FETCH_ASSOC);
                if(!$r||$r['situacao']!=='Inativa'||empty(RegularizacaoMalhaV9820::paradas($r)[0]['malha_pendente_v9818']))throw new DomainException('Rota pendente não encontrada.');
                if(!$post)return RegularizacaoMalhaV9820::formulario($r);
                $ator=(int)($_SESSION['user_id']??0);if($ator<1)throw new DomainException('Sessão inválida.');
                $p=RegularizacaoMalhaV9820::montarRascunho($r,$dados,$ator);
                $q=$this->conn->prepare("UPDATE rotas_mbescala SET paradas_json=? WHERE id=? AND sigla_cd=? AND situacao='Inativa'");$q->execute([MalhaV987Service::json($p),$id,$this->sigla_cd]);
                return ['status'=>'sucesso','msg'=>'Correções salvas. A rota permanece pendente até nova revisão validada.'];
            };
            $r=$post?(new MalhaV987Service($this->conn,$this->sigla_cd))->serializar($fn):$fn();echo json_encode($r,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        }catch(InvalidArgumentException|JsonException $e){http_response_code(422);echo json_encode(['status'=>'erro','msg'=>$e->getMessage()]);}
        catch(DomainException $e){http_response_code(409);echo json_encode(['status'=>'erro','msg'=>$e->getMessage()]);}
        catch(Throwable $e){error_log('[V9820/Regularizacao] '.get_class($e));http_response_code(409);echo json_encode(['status'=>'erro','msg'=>'Regularização não confirmada. Confira o estado e tente novamente.']);}
    }
    public function processRequest($action) {
        $method = $_SERVER['REQUEST_METHOD'];
        if(($method==='GET'&&$action==='rascunho_v9820')||($method==='POST'&&$action==='regularizar_v9820')){$this->regularizarV9820($action);return;}
        if (($method === 'POST' && in_array($action,['malha_v987_registrar','malha_v987_ativar'],true)) || ($method === 'GET' && in_array($action,['malha_v987_listar','malha_v987_backup','malha_v9820_fonte'],true))) { $this->malhaV987($action); return; }

        if ($method === 'GET') {
            if ($action === 'listar') {
                $stmt = $this->conn->prepare(
                    "SELECT * FROM rotas_mbescala WHERE sigla_cd = ? ORDER BY FIELD(dia_semana, 'Domingo', 'Segunda-feira', 'Terca-feira', 'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sabado'), horario_saida ASC, id ASC"
                );
                $stmt->execute([$this->sigla_cd]);
                echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
            } elseif ($action === 'previa_offload_lote') {
                require_once __DIR__ . '/../services/OffloadLoteService.php';
                try {
                    echo json_encode((new OffloadLoteService($this->conn, $this->sigla_cd))->previa(
                        explode(',', (string)($_GET['ids'] ?? '')), ($_GET['horarios_chegada'] ?? '') === '1'
                    ), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                } catch (InvalidArgumentException $e) {
                    http_response_code(422); echo json_encode(['status'=>'erro','msg'=>$e->getMessage()]);
                } catch (Throwable $e) {
                    error_log('[MBEscala/OffloadLote] previa: ' . get_class($e));
                    http_response_code(500); echo json_encode(['status'=>'erro','msg'=>'Prévia indisponível. Nenhuma rota alterada.']);
                }
            } elseif ($action === 'previa_offload') {
                require_once __DIR__ . '/../services/OffloadRotaService.php';
                try {
                    $id = (string)($_GET['id'] ?? '');
                    $chegadas = ($_GET['horarios_chegada'] ?? '') === '1';
                    echo json_encode((new OffloadRotaService($this->conn, $this->sigla_cd))
                        ->previa($id, $chegadas), JSON_UNESCAPED_UNICODE);
                } catch (InvalidArgumentException $e) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro','msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
                } catch (Throwable $e) {
                    error_log('[MBEscala/OffloadRota] previa indisponivel: ' . get_class($e));
                    http_response_code(500);
                    echo json_encode(['status'=>'erro','msg'=>'Nao foi possivel simular o offload da rota.']);
                }
            } elseif ($action === 'previa_recalculo') {
                require_once __DIR__ . '/../services/RecalculoRotaService.php';
                try {
                    $id = (string)($_GET['id'] ?? '');
                    echo json_encode((new RecalculoRotaService($this->conn, $this->sigla_cd))->previa($id), JSON_UNESCAPED_UNICODE);
                } catch (InvalidArgumentException $e) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro','msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
                } catch (Throwable $e) {
                    error_log('[MBEscala/Recalculo] falha na previa: ' . get_class($e));
                    http_response_code(500);
                    echo json_encode(['status'=>'erro','msg'=>'Não foi possível conferir a rota.']);
                }
            }

        } elseif ($method === 'POST') {
            if ($this->perfil !== 'admin') {
                http_response_code(403);
                echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado. Perfil view não pode editar rotas_mbescala.']);
                return;
            }
            if ($action === 'aplicar_offload_lote') {
                require_once __DIR__ . '/../services/OffloadLoteService.php';
                try {
                    $dados = json_decode(file_get_contents('php://input'), true);
                    if (!is_array($dados) || ($dados['confirmar'] ?? null) !== true || ($dados['horarios_chegada'] ?? null) !== true || !is_array($dados['rotas'] ?? null)) {
                        throw new InvalidArgumentException('Confirme a prévia do lote de horários de chegada.');
                    }
                    echo json_encode((new OffloadLoteService($this->conn, $this->sigla_cd))->aplicar($dados['rotas']), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                } catch (InvalidArgumentException $e) {
                    http_response_code(422); echo json_encode(['status'=>'erro','msg'=>$e->getMessage()]);
                } catch (Throwable $e) {
                    error_log('[MBEscala/OffloadLote] aplicacao: ' . get_class($e));
                    http_response_code(500); echo json_encode(['status'=>'erro','msg'=>'Processamento interrompido. Refaça a prévia para conferir o que foi gravado.']);
                }
                return;
            }
            if ($action === 'aplicar_offload') {
                require_once __DIR__ . '/../services/OffloadRotaService.php';
                try {
                    $dados = json_decode(file_get_contents('php://input'), true);
                    if (!is_array($dados) || ($dados['confirmar'] ?? null) !== true) {
                        throw new InvalidArgumentException('Confirme a aplicacao do offload depois da previa.');
                    }
                    echo json_encode((new OffloadRotaService($this->conn, $this->sigla_cd))->aplicar(
                        (string)($dados['id'] ?? ''), (string)($dados['token'] ?? ''),
                        ($dados['horarios_chegada'] ?? null) === true
                    ), JSON_UNESCAPED_UNICODE);
                } catch (InvalidArgumentException $e) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro','msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
                } catch (PDOException $e) {
                    error_log('[MBEscala/OffloadRota] falha de banco: ' . $e->getCode());
                    http_response_code(500);
                    echo json_encode(['status'=>'erro','msg'=>'Nao foi possivel atualizar a duracao. Nenhuma alteracao confirmada.']);
                } catch (RuntimeException $e) {
                    http_response_code(409);
                    echo json_encode(['status'=>'erro','msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
                } catch (Throwable $e) {
                    error_log('[MBEscala/OffloadRota] erro na aplicacao: ' . get_class($e));
                    http_response_code(500);
                    echo json_encode(['status'=>'erro','msg'=>'Nao foi possivel atualizar a duracao. Nenhuma alteracao confirmada.']);
                }
                return;
            }
            if ($action === 'recalcular') {
                require_once __DIR__ . '/../services/RecalculoRotaService.php';
                try {
                    $data = json_decode(file_get_contents('php://input'), true);
                    if (!is_array($data) || ($data['confirmar'] ?? false) !== true) {
                        throw new InvalidArgumentException('É necessária confirmação explícita após a prévia.');
                    }
                    $id = (string)($data['id'] ?? '');
                    $token = (string)($data['token'] ?? '');
                    echo json_encode((new RecalculoRotaService($this->conn, $this->sigla_cd))->aplicar($id,$token), JSON_UNESCAPED_UNICODE);
                } catch (InvalidArgumentException $e) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro','msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
                } catch (PDOException $e) {
                    error_log('[MBEscala/Recalculo] falha de banco: ' . $e->getCode());
                    http_response_code(500);
                    echo json_encode(['status'=>'erro','msg'=>'Falha ao recalcular a rota. Nenhuma atualização confirmada.']);
                } catch (RuntimeException $e) {
                    http_response_code(409);
                    echo json_encode(['status'=>'erro','msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
                } catch (Throwable $e) {
                    error_log('[MBEscala/Recalculo] falha na gravacao: ' . get_class($e));
                    http_response_code(500);
                    echo json_encode(['status'=>'erro','msg'=>'Falha ao recalcular a rota. Nenhuma atualização confirmada.']);
                }
                return;
            }
            if ($action === 'salvar') {
                $data = json_decode(file_get_contents("php://input"), true);
                if (!is_array($data) || !isset($data['grupo_exigido'], $data['id'])) {
                    http_response_code(422);
                    echo json_encode(['status' => 'erro', 'msg' => 'Dados obrigatórios da rota ausentes.']);
                    return;
                }
                try {
                    $data = ClassificacaoRota::normalizar(self::normalizarCadastro($data));
                } catch (InvalidArgumentException $e) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro','code'=>'ROTA_INVALIDA','msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
                    return;
                }
                // Compatibilidade: Restrito é Carreta restrita (valor interno mantido).
                // Nunca aceitar flag desligada para esse grupo, inclusive chamada direta à API.
                if ($data['grupo_exigido'] === 'Restrito') $data['is_restrito'] = 1;
                // Verifica existência — só aceita editar rotas_mbescala do próprio CD
                $chk = $this->conn->prepare("SELECT id FROM rotas_mbescala WHERE id=? AND sigla_cd=?");
                $chk->execute([$data['id'], $this->sigla_cd]);
                $existe = $chk->rowCount() > 0;

                // Verificar duplicata em outro CD é intencional (rotas_mbescala são globalmente únicas por ID)
                // Se não existe e não é edição, verifica se ID existe em qualquer CD
                if (!$existe && (!isset($data['is_edit']) || !$data['is_edit'])) {
                    $chkGlobal = $this->conn->prepare("SELECT id FROM rotas_mbescala WHERE id=?");
                    $chkGlobal->execute([$data['id']]);
                    if ($chkGlobal->rowCount() > 0) {
                        http_response_code(409);
                        echo json_encode(['status' => 'erro', 'msg' => 'ID já existe em outro CD.']);
                        return;
                    }
                }
                if ($existe && empty($data['is_edit'])) {
                    http_response_code(409);
                    echo json_encode(['status'=>'erro','msg'=>'ID ja existe neste CD. Abra a edicao da rota existente.']);
                    return;
                }

                if (isset($data['is_edit']) && $data['is_edit']) {
                    if (!$existe) {
                        http_response_code(404);
                        echo json_encode(['status'=>'erro','msg'=>'Rota nao encontrada neste CD.']);
                        return;
                    }
                    // A edicao direta precisa da mesma protecao operacional do Excel.
                    // Cor pode ser corrigida sem mexer nas escalas; horarios, dia,
                    // duração, perfil, situação e pernoite exigem revisão quando já existem viagens.
                    $stmtAtual = $this->conn->prepare('SELECT * FROM rotas_mbescala WHERE id = ? AND sigla_cd = ? LIMIT 1');
                    $stmtAtual->execute([$data['id'], $this->sigla_cd]);
                    $rotaAtual = $stmtAtual->fetch(PDO::FETCH_ASSOC);
                    $paradasPendentes = json_decode((string)($rotaAtual['paradas_json'] ?? ''), true);
                    if ($data['situacao'] === 'Ativa' && !empty($paradasPendentes[0]['malha_pendente_v9818'])) {
                        http_response_code(409);
                        echo json_encode(['status'=>'erro','msg'=>'Complete as pendências e publique uma revisão validada da malha antes de ativar esta rota.']);
                        return;
                    }
                    $camposOperacionais = ['grupo_exigido', 'dia_semana', 'situacao', 'horario_saida',
                        'duracao_estimada_hs', 'is_pernoite', 'is_restrito'];
                    $mudancasOperacionais = [];
                    foreach ($camposOperacionais as $campo) {
                        $antes = $rotaAtual[$campo] ?? null;
                        $depois = $data[$campo] ?? null;
                        if ($campo === 'horario_saida') {
                            // Segundos tambem afetam sobreposicao/interjornada;
                            // nao podem contornar a trava de escalas futuras.
                            $diferente = (string)$antes !== (string)$depois;
                        } elseif ($campo === 'duracao_estimada_hs') {
                            $diferente = (int)round((float)$antes * 100) !== (int)round((float)$depois * 100);
                        } else {
                            $diferente = (string)$antes !== (string)$depois;
                        }
                        if ($diferente) $mudancasOperacionais[] = $campo;
                    }
                    if (!$mudancasOperacionais) {
                        $stmtCor = $this->conn->prepare('UPDATE rotas_mbescala SET cor=? WHERE id=? AND sigla_cd=?');
                        $stmtCor->execute([$data['cor'], $data['id'], $this->sigla_cd]);
                        echo json_encode(['status' => 'sucesso', 'msg' => 'Rota atualizada']);
                        return;
                    }
                    if ($mudancasOperacionais) {
                        $stmtFuturas = $this->conn->prepare(
                            "SELECT id, (data_escala >= CURDATE() AND status_escala <> 'Cancelada') AS futura_ativa
                               FROM escalas_mbescala WHERE id_rota = ? ORDER BY futura_ativa DESC, id LIMIT 1"
                        );
                        $stmtFuturas->execute([$data['id']]);
                        $vinculo = $stmtFuturas->fetch(PDO::FETCH_ASSOC);
                        if ($vinculo) {
                            $futura = (int) $vinculo['futura_ativa'] === 1;
                            http_response_code(409);
                            echo json_encode(['status'=>'erro','code'=>$futura ? 'ROTA_COM_ESCALA_FUTURA' : 'ROTA_COM_HISTORICO',
                                'msg'=>($futura ? 'Rota com escala futura vinculada.' : 'Rota com histórico de viagens.')
                                    . ' A programação exige revisão versionada: ' . implode(', ', $mudancasOperacionais) . '.']);
                            return;
                        }
                    }
                    // Evita mudar perfil/restrição de uma rota e deixar alocações futuras
                    // incompatíveis ou Confirmadas sem ajudante F05.
                    require_once __DIR__ . '/../services/MotoristaElegibilidade.php';
                    $novoPerfil = [
                        'grupo_exigido' => $data['grupo_exigido'],
                        'is_restrito' => (int)($data['is_restrito'] ?? 0),
                    ];
                    $stmtImpacto = $this->conn->prepare(
                        "SELECT e.id, e.status_escala, e.id_ajudante,
                                m.grupo, m.grupos_adicionais,
                                a.identificacao as ajudante_identificacao, a.empresa as ajudante_empresa
                           FROM escalas_mbescala e
                           INNER JOIN motoristas_mbescala m ON m.id = e.id_motorista AND m.sigla_cd = ?
                           LEFT JOIN ajudantes_mbescala a ON a.id = e.id_ajudante AND a.sigla_cd = ?
                          WHERE e.id_rota = ? AND e.data_escala >= CURDATE()
                            AND e.status_escala NOT IN ('Cancelada', 'Extra Pendente')"
                    );
                    $stmtImpacto->execute([$this->sigla_cd, $this->sigla_cd, $data['id']]);
                    while ($escalaAtual = $stmtImpacto->fetch(PDO::FETCH_ASSOC)) {
                        if (!MotoristaElegibilidade::compativel($escalaAtual, $novoPerfil)) {
                            http_response_code(409);
                            echo json_encode(['status' => 'erro', 'msg' =>
                                'A alteração tornaria a escala ' . $escalaAtual['id'] .
                                ' incompatível. Desaloque/replaneje o motorista antes de alterar a rota.']);
                            return;
                        }
                        if ($escalaAtual['status_escala'] === 'Confirmada'
                            && MotoristaElegibilidade::exigeAjudante($novoPerfil)
                            && (!$escalaAtual['id_ajudante']
                                || trim((string)$escalaAtual['ajudante_identificacao']) === ''
                                || trim((string)$escalaAtual['ajudante_empresa']) === '')) {
                            http_response_code(409);
                            echo json_encode(['status' => 'erro', 'msg' =>
                                'Escala ' . $escalaAtual['id'] .
                                ' já confirmada e sem ajudante F05 válido. Regularize antes de restringir a rota.']);
                            return;
                        }
                    }
                    // Revalida a ausência de vínculos na própria operação de escrita,
                    // evitando uma corrida entre a conferência e a edição.
                    $sql  = "UPDATE rotas_mbescala SET grupo_exigido=?, dia_semana=?, situacao=?, horario_saida=?, duracao_estimada_hs=?, cor=?, is_pernoite=?, is_restrito=?, tempo_jornada_total_minutos=?, tempo_jornada_total_hm=? WHERE id=? AND sigla_cd=?";
                    if ($mudancasOperacionais) {
                        $sql .= " AND NOT EXISTS (SELECT 1 FROM escalas_mbescala e WHERE e.id_rota = rotas_mbescala.id)";
                    }
                    $stmt = $this->conn->prepare($sql);
                    $stmt->execute([
                        $data['grupo_exigido'], $data['dia_semana'], $data['situacao'],
                        $data['horario_saida'], $data['duracao_estimada_hs'],
                        isset($data['cor']) ? $data['cor'] : '#3b82f6',
                        isset($data['is_pernoite']) ? intval($data['is_pernoite']) : 0,
                        isset($data['is_restrito']) ? intval($data['is_restrito']) : 0,
                        $data['tempo_jornada_total_minutos'], $data['tempo_jornada_total_hm'],
                        $data['id'], $this->sigla_cd
                    ]);
                    if ($mudancasOperacionais && $stmt->rowCount() === 0) {
                        http_response_code(409);
                        echo json_encode(['status'=>'erro','code'=>'ALTERACAO_CONCORRENTE',
                            'msg'=>'A rota recebeu uma escala ou sofreu alteração concorrente. Recarregue antes de editar.']);
                        return;
                    }
                    echo json_encode(['status' => 'sucesso', 'msg' => 'Rota atualizada']);
                } else {
                    $sql  = "INSERT INTO rotas_mbescala (id, grupo_exigido, dia_semana, situacao, horario_saida, duracao_estimada_hs, cor, is_pernoite, is_restrito, sigla_cd, tempo_jornada_total_minutos, tempo_jornada_total_hm) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                    $stmt = $this->conn->prepare($sql);
                    $stmt->execute([
                        $data['id'], $data['grupo_exigido'], $data['dia_semana'],
                        $data['situacao'], $data['horario_saida'], $data['duracao_estimada_hs'],
                        isset($data['cor']) ? $data['cor'] : '#3b82f6',
                        isset($data['is_pernoite']) ? intval($data['is_pernoite']) : 0,
                        isset($data['is_restrito']) ? intval($data['is_restrito']) : 0,
                        $this->sigla_cd, $data['tempo_jornada_total_minutos'], $data['tempo_jornada_total_hm']
                    ]);
                    echo json_encode(['status' => 'sucesso', 'msg' => 'Rota adicionada']);
                }
            } elseif ($action === 'importar_excel') {
                // A planilha inteira e processada em uma unica requisicao e transacao.
                // Aumenta somente o limite PHP da rotina, sem alterar servidor/deploy.
                if (function_exists('set_time_limit')) @set_time_limit(180);
                $data = json_decode(file_get_contents("php://input"), true);
                if (is_array($data) && array_key_exists('diagnostico_malha_v985', $data)) {
                    $this->diagnosticoMalhaV985($data);
                    return;
                }
                if (!isset($data['rotas']) || !is_array($data['rotas']) || !array_is_list($data['rotas'])) {
                    echo json_encode(['status' => 'erro', 'msg' => 'Dados inválidos.']);
                    return;
                }

                // Fase 3.1: a planilha inteira precisa caber em UMA transacao.
                // Clientes antigos que enviarem lotes sao recusados antes de qualquer escrita.
                if (array_key_exists('all_ids', $data) || array_key_exists('is_last_batch', $data)) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro','code'=>'IMPORTACAO_ATOMICA_OBRIGATORIA',
                        'msg'=>'Atualize a pagina. A importacao por lotes foi desativada para evitar gravacao parcial.']);
                    return;
                }
                if (count($data['rotas']) === 0 || count($data['rotas']) > 1500) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro','code'=>'LIMITE_ROTAS',
                        'msg'=>'A planilha deve conter de 1 a 1500 rotas. Nenhuma alteracao aplicada.']);
                    return;
                }
                $idsUnicos = [];
                $paradasTotais = 0;
                foreach ($data['rotas'] as $item) {
                    if (!is_array($item)) {
                        http_response_code(422);
                        echo json_encode(['status'=>'erro','code'=>'ROTA_INVALIDA', 'msg'=>'Rota invalida no Excel.']);
                        return;
                    }
                    $id = trim((string)($item['id'] ?? ''));
                    if ($id === '' || strlen($id) > 50 || !preg_match('/^[A-Za-z0-9_-]+$/D', $id)
                        || isset($idsUnicos[strtoupper($id)])) {
                        http_response_code(422);
                        echo json_encode(['status'=>'erro','code'=>'ID_INVALIDO_OU_DUPLICADO',
                            'msg'=>'Codigo de rota ausente, invalido ou duplicado na planilha. Nenhuma alteracao aplicada.']);
                        return;
                    }
                    $idsUnicos[strtoupper($id)] = true;
                    if (isset($item['paradas']) && (!is_array($item['paradas']) || !array_is_list($item['paradas']))) {
                        http_response_code(422);
                        echo json_encode(['status'=>'erro','code'=>'PARADAS_INVALIDAS',
                            'msg'=>'A lista de paradas deve ser uma lista valida. Nenhuma alteracao aplicada.']);
                        return;
                    }
                    if (array_key_exists('situacao', $item) && $item['situacao'] !== null
                        && $item['situacao'] !== '' && !in_array($item['situacao'], ['Ativa', 'Inativa'], true)) {
                        http_response_code(422);
                        echo json_encode(['status'=>'erro','code'=>'SITUACAO_INVALIDA',
                            'msg'=>'Rota ' . $id . ': situacao desconhecida. Informe Ativa ou Inativa.']);
                        return;
                    }
                    $paradasTotais += count($item['paradas'] ?? []);
                }
                if ($paradasTotais > 10000) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro','code'=>'LIMITE_PARADAS',
                        'msg'=>'Planilha excede o limite de 10000 paradas. Nenhuma alteracao aplicada.']);
                    return;
                }

                require_once __DIR__ . '/../services/DeslocamentoLocalService.php';
                require_once __DIR__ . '/../services/ImportacaoRotasGuard.php';
                require_once __DIR__ . '/../services/ImportacaoInteligenteService.php';
                require_once __DIR__ . '/../services/OffloadImportacaoService.php';
                $deslocamento = new DeslocamentoLocalService($this->conn);

                $rotasExcel = array_map([ClassificacaoRota::class, 'normalizar'], $data['rotas']);
                $inseridas  = 0;
                $atualizadas = 0;
                $inativadas = 0;
                $pegadasCalculadas = 0;

                // PRE-VALIDACAO SOMENTE LEITURA: impedir que um Excel com lojas ainda
                // sem KM/tempo altere rotas, escalas ou gere duracao zero.
                foreach ($rotasExcel as $r) {
                    if (empty($r['id']) || empty($r['grupo_exigido']) || empty($r['dia_semana'])
                        || $r['dia_semana'] === 'Pendente') {
                        http_response_code(422);
                        echo json_encode(['status' => 'erro', 'code' => 'ROTA_INCOMPLETA',
                            'msg' => 'Planilha com rota sem ID, grupo ou dia da semana. Nenhuma alteracao aplicada.']);
                        return;
                    }
                    if (!in_array($r['dia_semana'], ['Domingo', 'Segunda-feira', 'Terca-feira',
                        'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sabado'], true)
                        || strlen((string)$r['grupo_exigido']) > 50) {
                        http_response_code(422);
                        echo json_encode(['status'=>'erro','code'=>'ROTA_CADASTRO_INVALIDO',
                            'msg'=>'Rota ' . $r['id'] . ': grupo ou dia da semana invalido.']);
                        return;
                    }
                    foreach (($r['paradas'] ?? []) as $p) {
                        if (!is_array($p) || trim((string)($p['sigla'] ?? '')) === ''
                            || empty($p['data']) || empty($p['hora'])
                            || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', (string)$p['hora'])
                            || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$p['data'])
                            || !checkdate((int)substr($p['data'], 5, 2), (int)substr($p['data'], 8, 2), (int)substr($p['data'], 0, 4))
                            || !strtotime($p['data'] . ' ' . $p['hora'])) {
                            http_response_code(422);
                            echo json_encode(['status' => 'erro', 'code' => 'PARADA_SEM_HORARIO',
                                'msg' => 'Rota ' . $r['id'] . ': parada sem codigo, data ou hora valida na planilha. Nenhuma alteracao aplicada.']);
                            return;
                        }
                    }
                }
                // Buscar o estado completo das rotas importadas. Nenhuma consulta
                // ou calculo e necessario para rotas que estao rigorosamente iguais.
                $idsPlanilha = array_values(array_map(static fn($r) => (string)$r['id'], $rotasExcel));
                $marks = implode(',', array_fill(0, count($idsPlanilha), '?'));
                $stmtIds = $this->conn->prepare('SELECT id, sigla_cd FROM rotas_mbescala WHERE id IN (' . $marks . ')');
                $stmtIds->execute($idsPlanilha);
                $idsExistentes = [];
                while ($ex = $stmtIds->fetch(PDO::FETCH_ASSOC)) {
                    $idsExistentes[(string)$ex['id']] = (string)$ex['sigla_cd'];
                }
                foreach ($rotasExcel as $r) {
                    $cdExistente = $idsExistentes[(string)$r['id']] ?? null;
                    if ($cdExistente !== null && $cdExistente !== $this->sigla_cd) {
                        http_response_code(409);
                        echo json_encode(['status'=>'erro','code'=>'ROTA_OUTRO_CD',
                            'msg'=>'Rota ' . $r['id'] . ' pertence a outro CD. Nenhuma alteracao aplicada.']);
                        return;
                    }
                    if ($cdExistente === null && empty($r['paradas'])) {
                        http_response_code(422);
                        echo json_encode(['status'=>'erro','code'=>'ROTA_SEM_PARADAS',
                            'msg'=>'Rota nova ' . $r['id'] . ' nao possui paradas. Nenhuma alteracao aplicada.']);
                        return;
                    }
                }
                $stmtAtuais = $this->conn->prepare('SELECT * FROM rotas_mbescala WHERE sigla_cd = ? AND id IN (' . $marks . ')');
                $stmtAtuais->execute(array_merge([$this->sigla_cd], $idsPlanilha));
                $rotasAtuais = [];
                while ($row = $stmtAtuais->fetch(PDO::FETCH_ASSOC)) $rotasAtuais[(string)$row['id']] = $row;

                // TASK 011: todo cadastro de rota com paradas precisa de offload por loja.
                // A consulta considera somente as lojas do CD e nao atualiza o banco.
                try {
                    $cadastrosOffload = OffloadImportacaoService::carregarCadastro(
                        $this->conn, $this->sigla_cd, $rotasExcel
                    );
                    $previsoesOffload = [];
                    $pendenciasOffload = [];
                    foreach ($rotasExcel as $r) {
                        if (empty($r['paradas'])) continue;
                        try {
                            $previsoesOffload[(string)$r['id']] = OffloadImportacaoService::calcularRota(
                                $r, $cadastrosOffload, true
                            );
                        } catch (InvalidArgumentException $e) {
                            $pendenciasOffload[] = ['rota'=>(string)$r['id'],
                                'motivo'=>$e->getMessage()];
                        }
                    }
                    if ($pendenciasOffload) {
                        http_response_code(422);
                        echo json_encode(['status'=>'erro', 'code'=>'OFFLOAD_PENDENTE',
                            'msg'=>count($pendenciasOffload) . ' rota(s) com tipo, CXS, offload ou horario pendente. '
                                . 'Confira a coluna AG do Cadastro de Rotas, os horarios e o tipo/regra no Cadastro de Lojas. Nenhuma alteracao aplicada.',
                            'total_pendencias'=>count($pendenciasOffload),
                            'pendencias'=>array_slice($pendenciasOffload, 0, 30)], JSON_UNESCAPED_UNICODE);
                        return;
                    }
                } catch (Throwable $e) {
                    error_log('[MBEscala/TASK011] falha ao ler cadastro de offload: ' . get_class($e));
                    http_response_code(500);
                    echo json_encode(['status'=>'erro','code'=>'OFFLOAD_INDISPONIVEL',
                        'msg'=>'Nao foi possivel conferir tipos e caixas. Nenhuma alteracao aplicada.']);
                    return;
                }
                $analise = ImportacaoInteligenteService::analisar($rotasExcel, $rotasAtuais);
                $analise = OffloadImportacaoService::integrarAnalise(
                    $analise, $rotasExcel, $rotasAtuais, $previsoesOffload
                );
                $rotasComParadas = $analise['rotas_calculo'];
                // Evita reconsultar o cache de TODA a malha e recalcular rotas
                // intactas, inclusive quando o cache for posteriormente editado.
                $resultadoCache = $rotasComParadas
                    ? $deslocamento->consultarRotas($this->sigla_cd, $rotasComParadas)
                    : ['dados'=>[], 'pendencias'=>[]];
                if ($resultadoCache['pendencias']) {
                    http_response_code(422);
                    echo json_encode([
                        'status'=>'erro', 'code'=>'LOJAS_SEM_METRICAS',
                        'msg'=>count($resultadoCache['pendencias']) . ' parada(s) alterada(s) sem KM/tempo validos. Cadastre as pendencias antes de importar. Nenhuma alteracao aplicada.',
                        'total_pendencias'=>count($resultadoCache['pendencias']),
                        'pendencias'=>array_slice($resultadoCache['pendencias'], 0, 30),
                    ]);
                    return;
                }
                $cacheLojas = $resultadoCache['dados'];
                $planos = self::calcularPlanosImportacao($rotasComParadas, $cacheLojas);
                try {
                    self::integrarOffloadNosPlanos($planos, $rotasComParadas, $previsoesOffload,
                        $rotasAtuais, $analise);
                } catch (RuntimeException $e) {
                    http_response_code(409);
                    echo json_encode(['status'=>'erro', 'code'=>'DURACAO_REVISAR',
                        'msg'=>$e->getMessage() . ' Nenhuma alteracao aplicada.'], JSON_UNESCAPED_UNICODE);
                    return;
                }
                $chaveRevisao = (string)($_SESSION['csrf_token'] ?? '');
                $tokenPrevia = ImportacaoInteligenteService::token($rotasExcel, $rotasAtuais,
                    $cacheLojas, $this->sigla_cd, $chaveRevisao, $cadastrosOffload);
                // TASK 012A: mostrar impacto ANTES de rejeitar a importacao.
                // Nenhuma escala futura e modificada; a trava continua no COMMIT.
                require_once __DIR__ . '/../services/ImpactoGanttService.php';
                try {
                    $escalasFuturas = ImpactoGanttService::carregarEscalas(
                        $this->conn, $this->sigla_cd, $analise['rotas_mudadas']
                    );
                    $impactoGantt = ImpactoGanttService::resumir(
                        $analise['rotas_mudadas'], $planos, $rotasAtuais, $escalasFuturas
                    );
                } catch (Throwable $e) {
                    error_log('[MBEscala/TASK012] Falha ao consultar impacto: ' . get_class($e));
                    http_response_code(503);
                    echo json_encode(['status'=>'erro','code'=>'IMPACTO_INDISPONIVEL',
                        'msg'=>'Nao foi possivel avaliar as escalas futuras. Nenhuma alteracao aplicada.']);
                    return;
                }
                if (!$impactoGantt['exige_replanejamento']) {
                    // Sem escalas futuras, manter todas as demais travas da previa antiga.
                    try {
                        $this->validarMudancasImportacao($analise['rotas_mudadas'], $planos, false);
                    } catch (PDOException $e) {
                        error_log('[MBEscala/Importacao] falha de banco na revisao: ' . $e->getCode());
                        http_response_code(500);
                        echo json_encode(['status'=>'erro','code'=>'IMPORTACAO_INDISPONIVEL',
                            'msg'=>'Nao foi possivel conferir a importacao. Nenhuma alteracao aplicada.']);
                        return;
                    } catch (RuntimeException $e) {
                        http_response_code(409);
                        echo json_encode(['status'=>'erro','code'=>'IMPORTACAO_REVISAR',
                            'msg'=>$e->getMessage()]);
                        return;
                    }
                }
                if (!empty($data['validar_apenas'])) {
                    $resumo = $analise['contagens'];
                    $detalhes = array_values(array_filter($analise['itens'],
                        static fn($item) => $item['tipo'] !== 'inalterada'));
                    echo json_encode(['status'=>'sucesso', 'validado'=>true,
                        'rotas'=>count($rotasExcel), 'paradas'=>$paradasTotais,
                        'resumo'=>$resumo, 'alteracoes'=>array_slice($detalhes, 0, 60),
                        'detalhes_omitidos'=>max(0, count($detalhes) - 60),
                        'previsoes_offload'=>self::resumoPrevisoes($rotasComParadas, $previsoesOffload),
                        'impacto_gantt'=>$impactoGantt,
                        'token'=>$tokenPrevia], JSON_UNESCAPED_UNICODE);
                    return;
                }
                // Obrigatorio revisar a previa antes de qualquer escrita.
                // Previa de impacto nao e uma autorizacao para alterar pessoas.
                // Mantem a trava antiga ate a etapa de validacao completa da cadeia.
                if ($impactoGantt['exige_replanejamento']) {
                    http_response_code(409);
                    echo json_encode(['status'=>'erro','code'=>'REPLANEJAMENTO_NECESSARIO',
                        'msg'=>'Ha escalas futuras vinculadas. Confira a previa de impacto; nenhuma escala, distancia ou tempo foi alterado.']);
                    return;
                }
                if (($data['confirmar'] ?? null) !== true || !is_string($data['token'] ?? null)
                    || !hash_equals($tokenPrevia, $data['token'])) {
                    http_response_code(409);
                    echo json_encode(['status'=>'erro','code'=>'PREVIA_OBRIGATORIA',
                        'msg'=>'A previa mudou ou nao foi confirmada. Reimporte e confira antes de publicar.']);
                    return;
                }
                if ($analise['contagens']['novas'] + $analise['contagens']['alteradas'] === 0) {
                    echo json_encode(['status'=>'sucesso','inseridas'=>0,'atualizadas'=>0,'inalteradas'=>count($rotasExcel),
                        'inativadas'=>0,'pegadas_calculadas'=>0]);
                    return;
                }

                // ─── PASSO 1: Upsert básico das rotas ──────────────────────
                try {
                    $this->conn->beginTransaction();
                    // Trava e compara o estado da malha ao que o operador aprovou.
                    // Qualquer alteracao concorrente exige nova previa.
                    $stmtLockAtuais = $this->conn->prepare(
                        'SELECT * FROM rotas_mbescala WHERE sigla_cd = ? AND id IN (' . $marks . ') FOR UPDATE');
                    $stmtLockAtuais->execute(array_merge([$this->sigla_cd], $idsPlanilha));
                    $atuaisFechadas = [];
                    while ($row = $stmtLockAtuais->fetch(PDO::FETCH_ASSOC)) {
                        $atuaisFechadas[(string)$row['id']] = $row;
                    }
                    $cacheFechado = $rotasComParadas
                        ? $deslocamento->consultarRotas($this->sigla_cd, $rotasComParadas, true)
                        : ['dados'=>[], 'pendencias'=>[]];
                    if ($cacheFechado['pendencias']) {
                        throw new RuntimeException('KM/minutos alterados durante a importacao. Atualize a previa.');
                    }
                    $cacheLojas = $cacheFechado['dados'];
                    $cadastrosFechados = OffloadImportacaoService::carregarCadastro(
                        $this->conn, $this->sigla_cd, $rotasExcel, true
                    );
                    $tokenAtual = ImportacaoInteligenteService::token($rotasExcel, $atuaisFechadas,
                        $cacheLojas, $this->sigla_cd, $chaveRevisao, $cadastrosFechados);
                    if (!hash_equals($tokenPrevia, $tokenAtual)) {
                        throw new RuntimeException('CXS, tipo, regra, horario ou cadastro mudaram desde a previa. Confira novamente.');
                    }
                    $planos = self::calcularPlanosImportacao($rotasComParadas, $cacheLojas);
                    self::integrarOffloadNosPlanos($planos, $rotasComParadas, $previsoesOffload,
                        $atuaisFechadas, $analise);
                    $this->validarMudancasImportacao($analise['rotas_mudadas'], $planos, true);
                    $rotasParaRecalcular = [];
                    $inalteradas = 0;

                    $chk        = $this->conn->prepare("SELECT id FROM rotas_mbescala WHERE id=? AND sigla_cd=?");
                    // horario_saida sem padrão fixo — será calculado com base na pegada
                    $stmtInsert = $this->conn->prepare("INSERT INTO rotas_mbescala (id, grupo_exigido, dia_semana, situacao, horario_saida, duracao_estimada_hs, cor, is_pernoite, is_restrito, sigla_cd) VALUES (?, ?, ?, ?, '00:00:00', 0, '#3b82f6', 0, ?, ?)");

                    // Leitura apenas: a importação não pode transformar uma escala já
                    // atribuída em incompatível ao atualizar o grupo da rota.
                    require_once __DIR__ . '/../services/MotoristaElegibilidade.php';
                    $stmtPerfilAtual = $this->conn->prepare(
                        'SELECT is_restrito FROM rotas_mbescala WHERE id = ? AND sigla_cd = ? LIMIT 1'
                    );
                    $stmtAlocados = $this->conn->prepare(
                        "SELECT e.id, e.status_escala, e.id_ajudante,
                                m.grupo, m.grupos_adicionais,
                                a.identificacao as ajudante_identificacao, a.empresa as ajudante_empresa
                           FROM escalas_mbescala e
                           JOIN motoristas_mbescala m ON m.id = e.id_motorista AND m.sigla_cd = ?
                           LEFT JOIN ajudantes_mbescala a ON a.id = e.id_ajudante AND a.sigla_cd = ?
                          WHERE e.id_rota = ? AND e.data_escala >= CURDATE()
                            AND e.status_escala NOT IN ('Cancelada', 'Extra Pendente')"
                    );
                    foreach ($rotasExcel as $r) {
                        $chk->execute([$r['id'], $this->sigla_cd]);
                        $existeRota = (bool)$chk->fetch(PDO::FETCH_ASSOC);
                        if ($existeRota) {
                            $stmtAtual = $this->conn->prepare('SELECT * FROM rotas_mbescala WHERE id = ? AND sigla_cd = ? FOR UPDATE');
                            $stmtAtual->execute([$r['id'], $this->sigla_cd]);
                            $atual = $stmtAtual->fetch(PDO::FETCH_ASSOC);
                            if (!$atual) throw new RuntimeException('Rota ' . $r['id'] . ' mudou durante a importacao. Tente novamente.');
                            $item = $analise['itens'][(string)$r['id']];
                            if ($item['tipo'] === 'inalterada') {
                                $inalteradas++;
                                continue;
                            }
                            if ($item['recalcular']) $rotasParaRecalcular[$r['id']] = true;
                            $stmtPerfilAtual->execute([$r['id'], $this->sigla_cd]);
                            $flagAtual = (int)$stmtPerfilAtual->fetchColumn();
                            $perfilDestino = [
                                'grupo_exigido' => $r['grupo_exigido'],
                                'is_restrito' => ($r['grupo_exigido'] === 'Restrito') ? 1 : $flagAtual
                            ];
                            $stmtAlocados->execute([$this->sigla_cd, $this->sigla_cd, $r['id']]);
                            while ($alocada = $stmtAlocados->fetch(PDO::FETCH_ASSOC)) {
                                if (!MotoristaElegibilidade::compativel($alocada, $perfilDestino)) {
                                    throw new RuntimeException('Importação bloqueada: rota ' . $r['id'] .
                                        ' possui escala futura ' . $alocada['id'] .
                                        ' incompatível com o novo grupo. Replaneje antes.');
                                }
                                if ($alocada['status_escala'] === 'Confirmada'
                                    && MotoristaElegibilidade::exigeAjudante($perfilDestino)
                                    && (!$alocada['id_ajudante']
                                        || trim((string)$alocada['ajudante_identificacao']) === ''
                                        || trim((string)$alocada['ajudante_empresa']) === '')) {
                                    throw new RuntimeException('Importação bloqueada: escala ' . $alocada['id'] .
                                        ' precisa de ajudante F05 antes de restringir a rota ' . $r['id']);
                                }
                            }
                            // Atualizacao parcial: preservar colunas sem mudanca.
                            $camposMudados = ImportacaoRotasGuard::diferencas($atual, $r, null);
                            $definicoes = [];
                            $argumentos = [];
                            $camposEditaveis = ['grupo_exigido', 'dia_semana', 'situacao'];
                            foreach ($camposEditaveis as $campo) {
                                if (!in_array($campo, $camposMudados, true)) continue;
                                $definicoes[] = $campo . ' = ?';
                                $argumentos[] = $campo === 'situacao'
                                    ? $analise['itens'][(string)$r['id']]['situacao'] : $r[$campo];
                            }
                            if (in_array('is_restrito', $camposMudados, true) && $r['grupo_exigido'] === 'Restrito') {
                                $definicoes[] = 'is_restrito = 1';
                            }
                            if ($definicoes) {
                                $argumentos[] = $r['id'];
                                $argumentos[] = $this->sigla_cd;
                                $up = $this->conn->prepare('UPDATE rotas_mbescala SET ' . implode(', ', $definicoes)
                                    . ' WHERE id = ? AND sigla_cd = ?');
                                $up->execute($argumentos);
                            }
                            $destino = $analise['itens'][(string)$r['id']]['situacao'];
                            if ($atual['situacao'] !== 'Inativa' && $destino === 'Inativa') $inativadas++;
                            $atualizadas++;
                        } else {
                            if (empty($r['paradas'])) {
                                throw new RuntimeException('Rota nova ' . $r['id'] . ' sem paradas: cadastro manual ou Excel completo obrigatorio.');
                            }
                            $chkGlobal = $this->conn->prepare("SELECT id FROM rotas_mbescala WHERE id=?");
                            $chkGlobal->execute([$r['id']]);
                            if ($chkGlobal->rowCount() == 0) {
                                $stmtInsert->execute([$r['id'], $r['grupo_exigido'], $r['dia_semana'],
                                    $analise['itens'][(string)$r['id']]['situacao'],
                                    $r['grupo_exigido'] === 'Restrito' ? 1 : 0, $this->sigla_cd]);
                                $rotasParaRecalcular[$r['id']] = true;
                                $inseridas++;
                            } else {
                                throw new RuntimeException('Rota ' . $r['id'] . ' pertence a outro CD e nao pode ser importada.');
                            }
                        }
                    }

                    // Fase 1: NAO inativar automaticamente rotas ausentes do Excel.
                    // Isso evita desativacao por upload parcial do arquivo.

                    // ─── PASSO 2: Calcular usando somente o cache do CD ───────────
                    // Uma unica transacao cobre atualizacao e calculo: falha => rollback.
                    if (!empty($rotasComParadas)) {
                        // Salvar dados calculados em cada rota
                        $stmtCalc = $this->conn->prepare(
                            "UPDATE rotas_mbescala SET
                                primeira_loja_data          = ?,
                                primeira_loja_hora          = ?,
                                ultima_loja_data            = ?,
                                ultima_loja_hora            = ?,
                                tempo_pegada_minutos        = ?,
                                tempo_pegada_decimal        = ?,
                                distancia_cd_loja1_km       = ?,
                                horario_saida               = ?,
                                duracao_estimada_hs         = ?,
                                tempo_jornada_total_minutos = ?,
                                tempo_jornada_total_hm      = ?,
                                eh_pernoite_calculado       = ?,
                                is_pernoite                 = ?,
                                motivo_pernoite             = ?,
                                qtd_dias_rota               = ?,
                                paradas_json                = ?
                             WHERE id = ? AND sigla_cd = ?"
                        );

                        foreach ($rotasExcel as $r) {
                            $idRota = (string)$r['id'];
                            if (!isset($rotasParaRecalcular[$idRota]) || !isset($planos[$idRota])) continue;
                            $p = $planos[$idRota];
                            $stmtCalc->execute([
                                $p['primeira_loja_data'], $p['primeira_loja_hora'],
                                $p['ultima_loja_data'], $p['ultima_loja_hora'],
                                $p['tempo_pegada_minutos'], $p['tempo_pegada_decimal'],
                                $p['distancia_cd_loja1_km'], $p['horario_saida'],
                                $p['duracao_estimada_hs'], $p['tempo_jornada_total_minutos'],
                                $p['tempo_jornada_total_hm'], $p['eh_pernoite_calculado'],
                                $p['is_pernoite'], $p['motivo_pernoite'], $p['qtd_dias_rota'],
                                $p['paradas_json'], $idRota, $this->sigla_cd
                            ]);
                            $pegadasCalculadas++;
                        }
                    }

                    $this->conn->commit();
                    echo json_encode([
                        'status'             => 'sucesso',
                        'inseridas'          => $inseridas,
                        'atualizadas'        => $atualizadas,
                        'inativadas'         => $inativadas,
                        'pegadas_calculadas' => $pegadasCalculadas,
                        'inalteradas' => $inalteradas,
                    ]);
                } catch (\Throwable $e) {
                    if ($this->conn->inTransaction()) $this->conn->rollBack();
                    http_response_code($e instanceof PDOException ? 500 : 422);
                    if ($e instanceof PDOException) {
                        error_log('[MBEscala] Importacao de rotas falhou (PDO code ' . $e->getCode() . ')');
                    }
                    echo json_encode([
                        'status' => 'erro',
                        'code' => 'IMPORTACAO_REVERTIDA',
                        'msg' => $e instanceof PDOException
                            ? 'Erro ao gravar rotas. Transacao revertida; nenhuma alteracao do lote foi confirmada.'
                            : $e->getMessage() . ' Nenhuma alteracao da planilha foi confirmada.',
                    ]);
                }
            }

        } elseif ($method === 'DELETE') {
            if ($this->perfil !== 'admin') {
                http_response_code(403);
                echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado.']);
                return;
            }
            if ($action === 'excluir') {
                $id   = isset($_GET['id']) ? $_GET['id'] : '';
                // Exclusao fisica nao pode orfanar escalas historicas (FK SET NULL).
                $this->conn->beginTransaction();
                try {
                    $lock = $this->conn->prepare('SELECT id FROM rotas_mbescala WHERE id=? AND sigla_cd=? FOR UPDATE');
                    $lock->execute([$id, $this->sigla_cd]);
                    if (!$lock->fetchColumn()) {
                        $this->conn->rollBack();
                        http_response_code(404);
                        echo json_encode(['status'=>'erro','msg'=>'Rota nao encontrada neste CD.']);
                        return;
                    }
                    $historico = $this->conn->prepare('SELECT COUNT(*) FROM escalas_mbescala WHERE id_rota=?');
                    $historico->execute([$id]);
                    if ((int)$historico->fetchColumn() > 0) {
                        $this->conn->rollBack();
                        http_response_code(409);
                        echo json_encode(['status'=>'erro','code'=>'ROTA_COM_HISTORICO',
                            'msg'=>'Rota possui escalas historicas ou futuras. Inative a rota em vez de exclui-la.']);
                        return;
                    }
                    $stmt = $this->conn->prepare('DELETE FROM rotas_mbescala WHERE id=? AND sigla_cd=?');
                    $stmt->execute([$id, $this->sigla_cd]);
                    $this->conn->commit();
                    echo json_encode(['status'=>'sucesso','msg'=>'Rota removida sem escalas vinculadas.']);
                } catch (Throwable $e) {
                    if ($this->conn->inTransaction()) $this->conn->rollBack();
                    http_response_code(500);
                    error_log('[MBEscala] Falha na exclusao segura de rota: ' . $e->getMessage());
                    echo json_encode(['status'=>'erro','msg'=>'Nao foi possivel excluir a rota.']);
                }
            }
        }
    }
}
