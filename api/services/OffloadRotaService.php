<?php
declare(strict_types=1);

/**
 * TASK 004 - Previa e aplicacao EXPLICITAS do offload na duracao de rota.
 *
 * Convencao operacional, a ser confirmada pelo usuario: os horarios das
 * paradas sao de CHEGADA. O intervalo entre a primeira e a ultima chegada
 * ja contem descarga e deslocamento das paradas anteriores. Apenas a descarga
 * da ULTIMA parada acontece fora da janela conhecida, evitando dupla contagem.
 * Nao estima trechos loja->loja a partir de metricas CD->loja.
 *
 * Nao afeta importacao Excel, banco historico, rotas sem previa, nem escalas.
 */
require_once __DIR__ . '/OffloadService.php';
require_once __DIR__ . '/DeslocamentoLocalService.php';
require_once __DIR__ . '/RecalculoRotaService.php';
require_once __DIR__ . '/OffloadImportacaoService.php';

final class OffloadRotaService
{
    private PDO $conn;
    private string $cd;

    public function __construct(PDO $conn, string $cd)
    {
        if (!preg_match('/^[A-Z0-9_-]{2,10}$/D', $cd)) {
            throw new InvalidArgumentException('CD invalido.');
        }
        $this->conn = $conn;
        $this->cd = $cd;
    }

    public function previa(string $id, bool $horariosSaoChegadas, bool $lote = false): array
    {
        self::exigirPremissa($horariosSaoChegadas);
        $rota = $this->buscarRota($id, false);
        if ($lote) self::validarCaixasLote($rota);
        $plano = $this->calcular($rota, false);
        $vinculos = ProgramacaoRotaVinculos::contar($this->conn, (string) $rota['id']);
        return $this->montarPrevia($rota, $plano, $vinculos);
    }

    public function aplicar(string $id, string $token, bool $horariosSaoChegadas, bool $lote = false): array
    {
        self::exigirPremissa($horariosSaoChegadas);
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new InvalidArgumentException('Execute a previa da duracao com offload antes de aplicar.');
        }
        // Mesma trava da geração/publicação, sem esperar em caso de disputa.
        $nomeTrava = 'MBEscala:plan:' . substr(hash('sha256', $this->cd), 0, 40);
        $trava = $this->conn->prepare('SELECT GET_LOCK(?, 0)');
        $trava->execute([$nomeTrava]);
        if ((int)$trava->fetchColumn() !== 1) throw new RuntimeException('Planejamento ocupado. Refaça a prévia após concluir a operação.');
        $trava->closeCursor();
        try {
            $this->conn->beginTransaction();
            // Ordem de lock: rota, cache, cadastro/regra, escalas futuras.
            $rota = $this->buscarRota($id, true);
            $lockCache = $this->conn->prepare('SELECT id_rota FROM pegada_cache_MBEscala WHERE sigla_cd = ? FOR UPDATE');
            $lockCache->execute([$this->cd]);
            $lockCache->fetchAll(PDO::FETCH_ASSOC);
            if ($lote) self::validarCaixasLote($rota);
            $plano = $this->calcular($rota, true);
            $vinculos = ProgramacaoRotaVinculos::contar($this->conn, (string) $rota['id'], true);
            $previa = $this->montarPrevia($rota, $plano, $vinculos);
            if (!hash_equals($previa['token'], $token)) {
                throw new RuntimeException('Rota, caixas, regras ou tempos alterados desde a previa. Confira novamente.');
            }
            if (!$previa['pode_aplicar']) {
                throw new RuntimeException(implode(' ', $previa['bloqueios']));
            }
            // Duracao e snapshot da descarga pertencem a mesma transacao.
            // Sequencia, datas e horarios originais das paradas sao preservados.
            $stmt = $this->conn->prepare('UPDATE rotas_MBEscala
                SET duracao_estimada_hs = ?, tempo_jornada_total_minutos = ?, tempo_jornada_total_hm = ?, paradas_json = ?
                WHERE id = ? AND sigla_cd = ?');
            $stmt->execute([
                $previa['proposto']['duracao_estimada_hs'],
                $previa['proposto']['tempo_jornada_total_minutos'],
                $previa['proposto']['tempo_jornada_total_hm'],
                json_encode($plano['paradas_propostas'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                $rota['id'], $this->cd,
            ]);
            $this->conn->commit();
            error_log('[MBEscala/OffloadRota] duracao confirmada CD=' . $this->cd . ' rota=' . $rota['id']);
            return ['status' => 'sucesso', 'msg' => 'Duracao atualizada com offload da ultima loja.',
                'rota' => $rota['id'], 'proposto' => $previa['proposto']];
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) $this->conn->rollBack();
            throw $e;
        } finally {
            $liberar = $this->conn->prepare('SELECT RELEASE_LOCK(?)');
            $liberar->execute([$nomeTrava]);
            $liberar->closeCursor();
        }
    }

    /** Atualização em massa não presume caixas padrão nem zero como entrega válida. */
    public static function validarCaixasLote(array $rota): void {
        $paradas = json_decode((string)($rota['paradas_json'] ?? ''), true);
        if (!is_array($paradas) || !array_is_list($paradas) || !$paradas) {
            throw new InvalidArgumentException('Rota sem paradas válidas.');
        }
        foreach ($paradas as $p) {
            if (!is_array($p)) throw new InvalidArgumentException('Parada inválida.');
            try {
                OffloadImportacaoService::caixasDaColunaAG($p, false, true);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException('Loja ' . (string)($p['sigla'] ?? '?') . ': ' . $e->getMessage() . ' Revise antes de aplicar em lote.');
            }
        }
    }

    private static function exigirPremissa(bool $confirmada): void
    {
        if (!$confirmada) {
            throw new InvalidArgumentException('Confirme que os horarios da planilha indicam CHEGADA as lojas.');
        }
    }

    private function buscarRota(string $id, bool $lock): array
    {
        $id = trim($id);
        if ($id === '' || strlen($id) > 50 || !preg_match('/^[A-Za-z0-9_-]+$/D', $id)) {
            throw new InvalidArgumentException('Codigo de rota invalido.');
        }
        $stmt = $this->conn->prepare('SELECT * FROM rotas_MBEscala WHERE sigla_cd = ? AND id = ?'
            . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$this->cd, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new InvalidArgumentException('Rota nao encontrada neste CD.');
        return $row;
    }

    private function carregarCadastro(array $paradas, bool $lock): array
    {
        $siglas = [];
        foreach ($paradas as $p) {
            if (is_array($p) && isset($p['sigla'])) {
                $siglas[strtoupper(trim((string)$p['sigla']))] = true;
            }
        }
        $siglas = array_keys($siglas);
        if (!$siglas || count($siglas) > 500) throw new InvalidArgumentException('Paradas invalidas.');
        $placeholders = implode(',', array_fill(0, count($siglas), '?'));
        $sql = "SELECT c.sigla_loja, c.situacao_cadastro, c.tipo_loja_id, c.caixas_previstas, c.versao_registro,
                       t.nome AS tipo_nome, t.ativo AS tipo_ativo,
                       r.id AS regra_id, r.versao AS regra_versao, r.unidade,
                       r.caixas_por_hora, r.tempo_por_caixa, r.minutos_fixos
                  FROM lojas_cadastro_mbescala c
             LEFT JOIN tipos_loja_mbescala t ON t.id = c.tipo_loja_id
             LEFT JOIN regras_offload_mbescala r ON r.tipo_loja_id = t.id AND r.ativo = 1
                 WHERE c.sigla_cd = ? AND c.sigla_loja IN ($placeholders)"
            . ($lock ? ' FOR UPDATE' : '');
        $stmt = $this->conn->prepare($sql);
        $stmt->execute(array_merge([$this->cd], $siglas));
        $cadastros = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cadastros[strtoupper(trim((string)$r['sigla_loja']))] = $r;
        }
        return $cadastros;
    }

    private function calcular(array $rota, bool $lock): array
    {
        $paradas = json_decode((string)($rota['paradas_json'] ?? ''), true);
        if (!is_array($paradas) || !array_is_list($paradas) || !$paradas || count($paradas) > 500) {
            throw new InvalidArgumentException('Rota sem paradas validas para calculo do offload.');
        }
        $cache = (new DeslocamentoLocalService($this->conn))->consultarRotas($this->cd, [
            ['id' => $rota['id'], 'paradas' => $paradas]
        ]);
        if (!empty($cache['pendencias'])) {
            throw new InvalidArgumentException('Distancia/tempo incompletos. Regularize o cadastro da rota antes de calcular o offload.');
        }
        $base = RecalculoRotaService::calcularDasParadas($rota, $cache['dados']);
        $cadastros = $this->carregarCadastro($paradas, $lock);
        return self::compor($rota, $base, $cadastros);
    }

    /**
     * Calculo puro testavel sem banco.
     * Datas absolutas sao utilizadas somente para identificar o intervalo
     * cronologico das paradas; o dia semanal da rota nao e alterado.
     */
    public static function compor(array $rota, array $base, array $cadastros): array
    {
        $paradas = json_decode((string)($rota['paradas_json'] ?? ''), true);
        if (!is_array($paradas) || !array_is_list($paradas) || !$paradas || count($paradas) > 500) {
            throw new InvalidArgumentException('Paradas da rota invalidas.');
        }
        $ordenadas = [];
        foreach ($paradas as $indice => $p) {
            if (!is_array($p)) throw new InvalidArgumentException('Parada invalida.');
            $sigla = strtoupper(trim((string)($p['sigla'] ?? '')));
            if ($sigla === '' || strlen($sigla) > 50) throw new InvalidArgumentException('Loja invalida nas paradas.');
            $data = self::dataValida((string)($p['data'] ?? ''));
            $hora = trim((string)($p['hora'] ?? ''));
            if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $hora)) {
                throw new InvalidArgumentException('Horario invalido na loja ' . $sigla);
            }
            $ordenadas[] = [
                'sigla' => $sigla,
                'instante' => $data . ' ' . (strlen($hora) === 5 ? $hora . ':00' : $hora),
                'loja' => $p,
                'indice' => $indice,
            ];
        }
        usort($ordenadas, static fn($a, $b) => strcmp($a['instante'], $b['instante']));
        $faltantes = [];
        foreach ($ordenadas as &$p) {
            $sigla = $p['sigla'];
            $cad = $cadastros[$sigla] ?? null;
            if (!$cad) {
                $faltantes[] = $sigla . ' (sem cadastro de offload)';
                continue;
            }
            if (!OffloadImportacaoService::permiteOffloadParada($cad, array_key_exists('caixas_previstas', $p['loja']))) {
                $faltantes[] = $sigla . ' (tipo, caixas ou regra pendentes/inativos)';
                continue;
            }
            try {
                $caixas = OffloadImportacaoService::caixasDaColunaAG($p['loja']);
                $resultado = OffloadService::calcular((int)$caixas, [
                    'ativo' => 1,
                    'unidade' => $cad['unidade'] ?? 'undefined',
                    'caixas_por_hora' => $cad['caixas_por_hora'] ?? null,
                    'tempo_por_caixa' => $cad['tempo_por_caixa'] ?? null,
                    'minutos_fixos' => $cad['minutos_fixos'] ?? 0,
                ]);
                $p['offload_minutos'] = $resultado['total_minutos'];
                $p['caixas_previstas'] = (int)$caixas;
                $p['tipo_loja'] = (string)($cad['tipo_nome'] ?? '');
                $p['regra_versao'] = (int)($cad['regra_versao'] ?? 0);
                $p['cadastro_versao'] = (int)($cad['versao_registro'] ?? 0);
                $p['loja'] = array_merge($p['loja'], [
                    'caixas_previstas' => (int)$caixas,
                    'offload_minutos' => $resultado['total_minutos'],
                    'fonte_cxs' => 'excel_coluna_ag',
                    'tipo_loja_id' => isset($cad['tipo_loja_id']) ? (int)$cad['tipo_loja_id'] : null,
                    'tipo_loja' => $p['tipo_loja'],
                    'regra_versao' => $p['regra_versao'],
                    'cadastro_versao' => $p['cadastro_versao'],
                    'previsao_chegada' => $p['instante'],
                    'previsao_saida' => (new DateTimeImmutable($p['instante'], new DateTimeZone('UTC')))
                        ->modify('+' . $resultado['total_minutos'] . ' minutes')->format('Y-m-d H:i:s'),
                ]);
            } catch (InvalidArgumentException $e) {
                $faltantes[] = $sigla . ' (' . $e->getMessage() . ')';
            }
        }
        unset($p);
        if ($faltantes) {
            throw new InvalidArgumentException('Offload pendente: ' . implode('; ', array_slice($faltantes, 0, 12))
                . (count($faltantes) > 12 ? ' e outras lojas.' : '.'));
        }

        $primeira = $ordenadas[0];
        $ultima = $ordenadas[count($ordenadas) - 1];
        $totalOffload = array_sum(array_column($ordenadas, 'offload_minutos'));
        $offloadUltima = (int)$ultima['offload_minutos'];
        // Os intervalos ja contem as descargas anteriores. Se um intervalo
        // for menor que a descarga da loja anterior, a premissa de horarios
        // de chegada nao se sustenta; a alteracao deve ser bloqueada.
        foreach ($ordenadas as $i => $p) {
            if ($i === 0) continue;
            $antes = $ordenadas[$i - 1];
            $saidaAnterior = strtotime($antes['instante'] . ' UTC') + (int)$antes['offload_minutos'] * 60;
            // Mesmo contrato da importacao: uma chegada em outra loja exige
            // um intervalo positivo depois da descarga, sem estimar seu tempo.
            if ($saidaAnterior >= strtotime($p['instante'] . ' UTC')) {
                throw new InvalidArgumentException('Intervalo entre ' . $antes['sigla'] . ' e ' . $p['sigla']
                    . ' nao permite deslocamento apos o offload estimado. Confira horarios/caixas antes de calcular.');
            }
        }
        $operacao = (int)($base['info']['operacao_minutos'] ?? -1);
        if ($operacao < 0) throw new InvalidArgumentException('Janela de operacao invalida.');
        $baseMin = (int)($base['campos']['tempo_jornada_total_minutos'] ?? -1);
        if ($baseMin < 0 || $baseMin > 50000) throw new InvalidArgumentException('Duracao de base invalida.');
        $propostoMin = $baseMin + $offloadUltima;
        if ($propostoMin > 59939) throw new InvalidArgumentException('Duracao excede o limite da coluna de horas.');
        $duracao = round($propostoMin / 60, 2);
        $pernoite = DeslocamentoLocalService::detectarPernoite(
            (string)$primeira['loja']['data'], (string)$ultima['loja']['data'], $duracao
        );
        $proposto = [
            'duracao_estimada_hs' => $duracao,
            'tempo_jornada_total_minutos' => $propostoMin,
            'tempo_jornada_total_hm' => intdiv($propostoMin, 60) . 'h ' . ($propostoMin % 60) . 'm',
        ];
        $paradasPropostas = $paradas;
        foreach ($ordenadas as $p) $paradasPropostas[$p['indice']] = $p['loja'];
        if (strlen(json_encode($paradasPropostas, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > 60000) {
            throw new InvalidArgumentException('Detalhes de offload excedem o espaco disponivel no cadastro.');
        }
        return [
            'proposto' => $proposto,
            'paradas_propostas' => $paradasPropostas,
            'pernoite_proposto' => (int)$pernoite['eh_pernoite'],
            'base' => $base['campos'],
            'detalhes' => [
                'modelo' => 'chegada_lojas',
                'aviso' => 'Os horarios sao CHEGADAS; a janela entre lojas ja inclui deslocamentos e offloads anteriores. Somente o offload da ultima parada foi acrescentado.',
                'ida_minutos' => (int)$base['info']['ida_minutos'],
                'operacao_entre_chegadas_minutos' => $operacao,
                'retorno_minutos' => (int)$base['info']['retorno_minutos'],
                'offload_total_lojas_minutos' => $totalOffload,
                'offload_adicionado_minutos' => $offloadUltima,
                'ultima_loja' => $ultima['sigla'],
                'lojas' => array_map(static fn($x) => [
                    'sigla_loja' => $x['sigla'], 'caixas_previstas' => $x['caixas_previstas'],
                    'tipo_loja' => $x['tipo_loja'], 'offload_minutos' => $x['offload_minutos'],
                    'regra_versao' => $x['regra_versao'], 'cadastro_versao' => $x['cadastro_versao'],
                    'chegada' => $x['instante'], 'fim_descarga' => $x['loja']['previsao_saida'],
                ], $ordenadas),
            ],
        ];
    }

    private static function dataValida(string $valor): string
    {
        $valor = trim($valor);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $valor)) $fmt = '!Y-m-d';
        elseif (preg_match('/^\d{1,2}\/\d{1,2}\/\d{2}$/D', $valor)) $fmt = '!n/j/y';
        elseif (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/D', $valor)) $fmt = '!n/j/Y';
        else throw new InvalidArgumentException('Data invalida na planilha de rotas.');
        $dt = DateTimeImmutable::createFromFormat($fmt, $valor, new DateTimeZone('UTC'));
        $err = DateTimeImmutable::getLastErrors();
        if (!$dt || ($err !== false && ($err['warning_count'] || $err['error_count']))) {
            throw new InvalidArgumentException('Data invalida na parada.');
        }
        return $dt->format('Y-m-d');
    }

    private static function mesmasHoras($anterior, $proposto): bool
    {
        return (int)round((float)$anterior * 100) === (int)round((float)$proposto * 100);
    }

    private function montarPrevia(array $rota, array $plano, array $vinculos): array
    {
        $proposto = $plano['proposto'];
        $atualMin = (int)($rota['tempo_jornada_total_minutos'] ?? -1);
        $atualHoras = (float)($rota['duracao_estimada_hs'] ?? -1);
        $alteracoes = [];
        if ($atualMin !== $proposto['tempo_jornada_total_minutos']) $alteracoes[] = 'tempo_jornada_total_minutos';
        if (!self::mesmasHoras($atualHoras, $proposto['duracao_estimada_hs'])) $alteracoes[] = 'duracao_estimada_hs';
        if (OffloadImportacaoService::offloadDiferente($rota, ['paradas' => $plano['paradas_propostas']])) {
            $alteracoes[] = 'offload_por_parada';
        }
        $bloqueios = [];
        if (($rota['situacao'] ?? '') !== 'Ativa') $bloqueios[] = 'Rota inativa. Ative/revise antes de alterar a duracao.';
        if ($vinculos['futuras'] > 0 && $alteracoes) {
            $bloqueios[] = "Há {$vinculos['futuras']} escala(s) futura(s) vinculada(s). Replaneje antes.";
        }
        if ($vinculos['historicas_ou_canceladas'] > 0 && $alteracoes) {
            $bloqueios[] = 'Rota com histórico de viagens. Revise a programação em um fluxo versionado antes de alterar o offload.';
        }
        // Duração longa não é erro cadastral e não prova um pernoite.
        // As flags existentes permanecem INALTERADAS; JornadaPernoite::exigePlano
        // continua a exigir prova de repouso pelo próprio tempo da viagem.
        $avisos = [];
        $excesso = max(0, (int)$proposto['tempo_jornada_total_minutos'] - 680);
        if ($excesso > 0) $avisos[] = 'Jornada excedida: +' . $excesso . ' min acima de 11h20. Alocação exige planejamento de repouso validado.';
        if ((int)($rota['is_pernoite'] ?? 0) !== $plano['pernoite_proposto']) {
            $avisos[] = 'Classificação de pernoite preservada; duração não comprova repouso.';
        }
        // Rotas ainda sem duracao (zero/NULL) nao sao overrides manuais.
        // Duracao positiva divergente pode ser ajuste manual: nunca sobrescrever.
        $baseRegistrada = RecalculoRotaService::incluirOffloadRegistrado($rota, ['campos' => $plano['base'], 'info' => []]);
        if ((float)($rota['duracao_estimada_hs'] ?? 0) > 0
            && !self::mesmasHoras($rota['duracao_estimada_hs'], $plano['base']['duracao_estimada_hs'] ?? 0)
            && !self::mesmasHoras($rota['duracao_estimada_hs'], $baseRegistrada['campos']['duracao_estimada_hs'])
            && !self::mesmasHoras($rota['duracao_estimada_hs'], $proposto['duracao_estimada_hs'])) {
            $bloqueios[] = 'A duracao atual diverge do calculo original (possivel ajuste manual). Revise antes de sobrescrever.';
        }
        // Impede aplicar offload sobre uma base com janela/partida alterada manualmente.
        if (!(int)($rota['is_pernoite'] ?? 0)
            && substr((string)($rota['horario_saida'] ?? ''), 0, 5)
                !== substr((string)($plano['base']['horario_saida'] ?? ''), 0, 5)) {
            $bloqueios[] = 'A saida atual difere do calculo das paradas. Reconciliar antes de aplicar.';
        }
        if (!$alteracoes) $bloqueios[] = 'Rota ja possui a duracao calculada. Nenhuma atualizacao necessaria.';
        $snapshot = [$this->cd, $rota, $plano, $vinculos, $bloqueios, $avisos];
        return [
            'status' => 'sucesso', 'rota' => $rota['id'], 'dia_semana' => $rota['dia_semana'],
            'atual' => ['duracao_estimada_hs' => $rota['duracao_estimada_hs'], 'tempo_jornada_total_minutos' => $atualMin],
            'proposto' => $proposto, 'detalhes' => $plano['detalhes'],
            'escalas_futuras' => $vinculos['futuras'], 'escalas_historicas_ou_canceladas' => $vinculos['historicas_ou_canceladas'],
            'alteracoes' => $alteracoes,
            'bloqueios' => $bloqueios, 'avisos' => $avisos, 'excesso_minutos' => $excesso, 'pode_aplicar' => !$bloqueios,
            'token' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
        ];
    }
}
